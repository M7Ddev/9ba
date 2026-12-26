<?php

namespace Tests\Feature;

use App\Models\Brew;
use App\Services\Coffee\TasteProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The taste profile: what ratings teach, how it is applied to a recipe, and
 * the endpoint the profile panel reads. Gemini is faked.
 */
class TasteProfileTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT = 'palate-user';

    private const SETUP = [
        'method' => 'V60',
        'roast' => 'Medium',
        'amount_ml' => 300,
        'taste' => 'Balanced',
        'language' => 'en',
        'origin' => 'Colombia',
        'process' => 'Washed',
        'grinder' => 'Comandante C40',
        'client_id' => self::CLIENT,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['gemini.api_key' => 'test-key-not-real']);
    }

    /**
     * Rated brews, oldest first. Each is [feedback] or [feedback, applied
     * extraction, applied strength, roast].
     *
     * @param  list<array{0: string, 1?: int, 2?: int, 3?: string}>  $ratings
     */
    private function rate(array $ratings, string $client = self::CLIENT): void
    {
        foreach ($ratings as $rating) {
            Brew::create([
                'client_id' => $client,
                'method' => 'V60',
                'roast' => $rating[3] ?? 'Medium',
                'origin' => 'Colombia',
                'process' => 'Washed',
                'amount_ml' => 300,
                'taste' => 'Balanced',
                'recipe' => ['coffee_grams' => 18.8, 'taste_profile' => [
                    'extraction' => $rating[1] ?? 0,
                    'strength' => $rating[2] ?? 0,
                ]],
                'feedback' => $rating[0],
            ]);
        }
    }

    private function learn(string $client = self::CLIENT): array
    {
        return (new TasteProfile)->learn($client);
    }

    public function test_nothing_is_learned_from_fewer_than_three_ratings(): void
    {
        $this->rate([['sour'], ['sour']]);

        $learned = $this->learn();
        $this->assertSame(2, $learned['rated']);
        $this->assertSame(0, $learned['extraction']);
    }

    public function test_sour_cups_teach_more_extraction_and_bitter_less(): void
    {
        $this->rate([['sour'], ['sour'], ['sour']]);
        $this->assertSame(1, $this->learn()['extraction']);

        $this->rate([['bitter'], ['bitter'], ['bitter']], 'bitter-user');
        $this->assertSame(-1, $this->learn('bitter-user')['extraction']);
    }

    public function test_weak_cups_teach_strength_and_say_nothing_about_extraction(): void
    {
        $this->rate([['weak'], ['weak'], ['weak']]);

        $learned = $this->learn();
        $this->assertSame(1, $learned['strength']);
        $this->assertSame(0, $learned['extraction']);
        $this->assertSame(0, $learned['extraction_samples']);
    }

    /** The point of the absolute scale: success does not undo itself. */
    public function test_a_correction_that_works_is_kept(): void
    {
        // Sour at first; then, brewed at +1, every cup was perfect.
        $this->rate([['sour'], ['sour'], ['sour'], ['perfect', 1], ['perfect', 1], ['perfect', 1], ['perfect', 1]]);

        $this->assertSame(1, $this->learn()['extraction']);
    }

    public function test_still_sour_after_a_correction_goes_one_step_further(): void
    {
        $this->rate([['sour'], ['sour', 1], ['sour', 1], ['sour', 1]]);

        $this->assertSame(2, $this->learn()['extraction']);
    }

    public function test_it_never_goes_past_two_steps(): void
    {
        $this->rate([['sour', 2], ['sour', 2], ['sour', 2]]);

        $this->assertSame(2, $this->learn()['extraction']);
    }

    public function test_recent_ratings_count_for_more(): void
    {
        // Three old sour cups, then three recent bitter ones at the same setting.
        $this->rate([['sour'], ['sour'], ['sour'], ['bitter'], ['bitter'], ['bitter']]);

        $this->assertSame(0, $this->learn()['extraction']);

        $this->rate([['bitter'], ['bitter'], ['bitter']]);
        $this->assertSame(-1, $this->learn()['extraction']);
    }

    public function test_a_roast_with_enough_ratings_gets_its_own_profile(): void
    {
        $this->rate([
            ['sour', 0, 0, 'Light'], ['sour', 0, 0, 'Light'], ['sour', 0, 0, 'Light'],
            ['perfect', 0, 0, 'Dark'], ['perfect', 0, 0, 'Dark'], ['bitter', 0, 0, 'Dark'],
        ]);

        $taste = new TasteProfile;
        $learned = $taste->learn(self::CLIENT);

        $this->assertSame(1, $taste->forRoast($learned, 'Light')['extraction']);
        $this->assertSame('Light', $taste->forRoast($learned, 'Light')['scope']);
        $this->assertSame(0, $taste->forRoast($learned, 'Dark')['extraction']);
        // Medium has no ratings of its own: the overall profile.
        $this->assertSame('all', $taste->forRoast($learned, 'Medium')['scope']);
    }

    public function test_a_roast_keeps_the_overall_answer_on_an_axis_it_has_no_ratings_for(): void
    {
        // Light roasts: sour, with nothing said about strength. Overall: weak too.
        $this->rate([
            ['sour', 0, 0, 'Light'], ['sour', 0, 0, 'Light'], ['sour', 0, 0, 'Light'],
            ['weak'], ['weak'], ['weak'],
        ]);

        $taste = new TasteProfile;
        $light = $taste->forRoast($taste->learn(self::CLIENT), 'Light');

        $this->assertSame(1, $light['extraction']);
        $this->assertSame(1, $light['strength']);
    }

    public function test_a_lean_below_a_full_step_is_reported_but_not_applied(): void
    {
        // The user's real mix: 3 perfect, 2 sour, 1 weak, 1 strong.
        $this->rate([['sour'], ['perfect'], ['weak'], ['sour'], ['strong'], ['perfect'], ['perfect']]);

        $learned = $this->learn();
        $this->assertSame(0, $learned['extraction']);
        $this->assertSame(0, $learned['strength']);
        $this->assertGreaterThan(0.25, $learned['extraction_lean']);
        $this->assertLessThan(0.5, $learned['extraction_lean']);

        $this->getJson('/api/taste-profile?client_id='.self::CLIENT)
            ->assertJsonPath('profile.lean.extraction', $learned['extraction_lean']);
    }

    public function test_adjusted_recipes_are_left_out_of_the_learning(): void
    {
        $this->rate([['sour'], ['sour'], ['sour']]);
        foreach (range(1, 4) as $i) {
            Brew::create([
                'client_id' => self::CLIENT, 'method' => 'V60', 'roast' => 'Medium', 'origin' => 'Colombia',
                'process' => 'Washed', 'amount_ml' => 300, 'taste' => 'Balanced', 'feedback' => 'perfect',
                'recipe' => ['coffee_grams' => 18, 'change_summary' => 'Ground finer.'],
            ]);
        }

        $this->assertSame(3, $this->learn()['rated']);
        $this->assertSame(1, $this->learn()['extraction']);
    }

    public function test_strength_is_not_applied_where_it_cannot_act(): void
    {
        $taste = new TasteProfile;
        $profile = ['extraction' => 1, 'strength' => 1, 'rated' => 5, 'scope' => 'all'];

        $this->assertSame(-0.5, $taste->adjustments($profile, 'V60', false)['ratio_shift']);
        $this->assertSame(0, $taste->adjustments($profile, 'Espresso', false)['strength']);
        $this->assertSame(0, $taste->adjustments($profile, 'Moka Pot', false)['strength']);
        $this->assertSame(0, $taste->adjustments($profile, 'V60', true)['strength']);
        // Extraction still applies everywhere.
        $this->assertSame(1, $taste->adjustments($profile, 'Espresso', false)['temp_adjust_c']);
    }

    public function test_only_the_second_step_changes_the_grind(): void
    {
        $taste = new TasteProfile;
        $at = fn (int $level) => $taste->adjustments(['extraction' => $level, 'strength' => 0, 'rated' => 5, 'scope' => 'all'], 'V60', false);

        $this->assertSame('none', $at(1)['grind_shift']);
        $this->assertSame('finer', $at(2)['grind_shift']);
        $this->assertSame('coarser', $at(-2)['grind_shift']);
        $this->assertSame(-2, $at(-2)['temp_adjust_c']);
    }

    // ── Applied to a real request ──────────────────────────────────────────

    private function toolTurn(array $calls): array
    {
        return ['candidates' => [[
            'content' => ['role' => 'model', 'parts' => array_map(
                fn ($call) => ['functionCall' => ['name' => $call[0], 'args' => $call[1]]],
                $calls,
            )],
        ]]];
    }

    private function fakeThreeTurns(string $ratio = '1:16'): void
    {
        Http::fake(['*' => Http::sequence()
            ->push($this->toolTurn([
                ['get_brew_history', ['client_id' => self::CLIENT]],
                ['get_bean_profile', ['origin' => 'Colombia', 'process' => 'Washed', 'roast' => 'Medium']],
            ]))
            ->push($this->toolTurn([
                ['get_grind_setting', ['grinder' => 'Comandante C40', 'method' => 'V60', 'adjustment' => 'none']],
                ['calculate_brew_ratio', ['method' => 'V60', 'water_ml' => 300, 'ratio' => $ratio]],
            ]))
            ->push(['candidates' => [[
                'content' => ['role' => 'model', 'parts' => [['text' => json_encode([
                    'coffee_grams' => 18, 'water_ml' => 300, 'ratio' => $ratio, 'water_temp_c' => 93,
                    'grind_size' => 'medium-fine', 'total_time' => '3:00',
                    'steps' => ['0:00 - Bloom with 50 ml.', '0:45 - Pour to 300 ml.'],
                    'notes' => 'Tuned to your taste.',
                    // A forged value the model echoed back must not survive.
                    'taste_profile' => ['extraction' => 2, 'strength' => 2],
                ])]]],
            ]]]),
        ]);
    }

    /** @return array<string, mixed>|null The named tool result the model was given. */
    private function sentToolResult(string $tool): ?array
    {
        $found = null;
        Http::assertSent(function ($request) use ($tool, &$found) {
            foreach (data_get($request->data(), 'contents', []) as $turn) {
                foreach ($turn['parts'] ?? [] as $part) {
                    if (($part['functionResponse']['name'] ?? null) === $tool) {
                        $found = $part['functionResponse']['response'];
                    }
                }
            }

            return true;
        });

        return $found;
    }

    public function test_a_learned_palate_shifts_the_recipe_and_is_recorded_with_it(): void
    {
        // Sour, and weak: extract more and brew stronger.
        $this->rate([['sour'], ['sour'], ['sour'], ['weak'], ['weak'], ['weak']]);
        $this->fakeThreeTurns();

        $response = $this->postJson('/api/recipes/generate', self::SETUP)
            ->assertOk()
            ->assertJsonPath('recipe.taste_profile.extraction', 1)
            ->assertJsonPath('recipe.taste_profile.strength', 1)
            ->assertJsonPath('recipe.taste_profile.temp_adjust_c', 1)
            ->assertJsonPath('recipe.taste_profile.ratio_shift', -0.5)
            // The model asked for 1:16; the profile wants 1:15.5.
            ->assertJsonPath('recipe.ratio', '1:15.5');

        $profile = $this->sentToolResult('get_bean_profile');
        $this->assertSame(94, $profile['recommended_temp_c']); // 93 + 1
        $this->assertSame('1:15.5', $profile['recommended_ratio']);
        $this->assertStringContainsString('ALREADY applied', $profile['taste_profile']['guidance']);

        $this->assertStringContainsString('ALREADY corrected', $this->sentToolResult('get_brew_history')['guidance']);

        // Saved with the brew, so rating this cup is learned on the right scale.
        $this->assertSame(1, Brew::find($response->json('brew_id'))->recipe['taste_profile']['extraction']);
    }

    public function test_with_learning_switched_off_nothing_changes(): void
    {
        $this->rate([['sour'], ['sour'], ['sour']]);
        $this->fakeThreeTurns();

        $this->postJson('/api/recipes/generate', self::SETUP + ['use_taste_profile' => false])
            ->assertOk()
            ->assertJsonMissingPath('recipe.taste_profile');

        $this->assertSame(93, $this->sentToolResult('get_bean_profile')['recommended_temp_c']);
        $this->assertFalse($this->sentToolResult('get_brew_history')['has_history']);
    }

    public function test_a_new_user_gets_a_standard_recipe_recorded_at_zero(): void
    {
        $this->fakeThreeTurns();

        $this->postJson('/api/recipes/generate', self::SETUP)
            ->assertOk()
            ->assertJsonPath('recipe.taste_profile.extraction', 0)
            ->assertJsonPath('recipe.taste_profile.strength', 0);

        $this->assertArrayNotHasKey('taste_profile', $this->sentToolResult('get_bean_profile'));
    }

    public function test_a_second_step_shifts_the_grind_on_top_of_the_process(): void
    {
        $this->rate([['sour', 1], ['sour', 1], ['sour', 1]]);
        $this->fakeThreeTurns();

        $this->postJson('/api/recipes/generate', self::SETUP)->assertOk()
            ->assertJsonPath('recipe.taste_profile.grind_shift', 'finer');

        // The model asked the grinder for 'none'; the guard sent 'finer'.
        $this->assertSame('finer', $this->sentToolResult('get_grind_setting')['adjustment']);
    }

    // ── The endpoint ──────────────────────────────────────────────────────

    public function test_the_endpoint_reports_the_profile_per_roast(): void
    {
        $this->rate([
            ['sour', 0, 0, 'Light'], ['sour', 0, 0, 'Light'], ['sour', 0, 0, 'Light'], ['weak'], ['weak'],
        ]);

        $this->getJson('/api/taste-profile?client_id='.self::CLIENT)
            ->assertOk()
            ->assertJsonPath('profile.rated', 5)
            ->assertJsonPath('profile.counts.sour', 3)
            ->assertJsonPath('profile.counts.weak', 2)
            ->assertJsonPath('profile.needed', 3)
            ->assertJsonPath('profile.overall.extraction', 1)
            ->assertJsonPath('profile.overall.strength', 1)
            ->assertJsonPath('profile.by_roast.0.scope', 'Light')
            ->assertJsonPath('profile.by_roast.0.temp_adjust_c', 1);
    }

    public function test_the_endpoint_only_reads_your_own_ratings(): void
    {
        $this->rate([['sour'], ['sour'], ['sour']], 'someone-else');

        $this->getJson('/api/taste-profile?client_id='.self::CLIENT)
            ->assertOk()
            ->assertJsonPath('profile.rated', 0)
            ->assertJsonPath('profile.overall.extraction', 0);

        $this->getJson('/api/taste-profile')->assertUnprocessable();
    }
}
