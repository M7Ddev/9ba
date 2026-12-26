<?php

namespace Tests\Feature;

use App\Models\Brew;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The live progress record a recipe request leaves for the browser to poll,
 * and the roast date's effect on the recipe. Gemini is faked throughout.
 */
class RecipeProgressAndFreshnessTest extends TestCase
{
    use RefreshDatabase;

    private const SETUP = [
        'method' => 'V60',
        'roast' => 'Medium',
        'amount_ml' => 300,
        'taste' => 'Balanced',
        'language' => 'en',
        'origin' => 'Colombia',
        'process' => 'Washed',
        'grinder' => 'Comandante C40',
        'client_id' => 'client-abc',
    ];

    private const PROGRESS_ID = 'a1b2c3d4-e5f6-4789-abcd-0123456789ab';

    protected function setUp(): void
    {
        parent::setUp();
        config(['gemini.api_key' => 'test-key-not-real']);
        $this->travelTo('2026-12-26 12:00:00');
    }

    /** @param  array<int, array{string, array<string, mixed>}>  $calls */
    private function toolTurn(array $calls): array
    {
        return ['candidates' => [[
            'content' => ['role' => 'model', 'parts' => array_map(
                fn ($call) => ['functionCall' => ['name' => $call[0], 'args' => $call[1]]],
                $calls,
            )],
        ]]];
    }

    private function recipeTurn(): array
    {
        return ['candidates' => [[
            'content' => ['role' => 'model', 'parts' => [['text' => json_encode([
                'coffee_grams' => 18,
                'water_ml' => 300,
                'ratio' => '1:16',
                'water_temp_c' => 93,
                'grind_size' => 'medium-fine',
                'total_time' => '3:00',
                'steps' => ['0:00 - Bloom with 50 ml.', '0:45 - Pour to 300 ml.'],
                'notes' => 'Roasted 2 days ago, so a longer bloom.',
            ])]]],
        ]]];
    }

    /** The three turns a normal generate takes. */
    private function fakeThreeTurns(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push($this->toolTurn([
                ['get_brew_history', ['client_id' => 'client-abc']],
                ['get_bean_profile', ['origin' => 'Colombia', 'process' => 'Washed', 'roast' => 'Medium']],
            ]))
            ->push($this->toolTurn([
                ['get_grind_setting', ['grinder' => 'Comandante C40', 'method' => 'V60', 'adjustment' => 'none']],
                ['calculate_brew_ratio', ['method' => 'V60', 'water_ml' => 300, 'ratio' => '1:16']],
            ]))
            ->push($this->recipeTurn()),
        ]);
    }

    /** The bean profile the model was given in turn 2's request. */
    private function sentProfile(): ?array
    {
        $profile = null;

        Http::assertSent(function ($request) use (&$profile) {
            foreach (data_get($request->data(), 'contents', []) as $turn) {
                foreach ($turn['parts'] ?? [] as $part) {
                    if (($part['functionResponse']['name'] ?? null) === 'get_bean_profile') {
                        $profile = $part['functionResponse']['response'];
                    }
                }
            }

            return true;
        });

        return $profile;
    }

    public function test_the_agent_leaves_a_record_of_each_step(): void
    {
        $this->fakeThreeTurns();

        $this->postJson('/api/recipes/generate', self::SETUP + ['progress_id' => self::PROGRESS_ID])
            ->assertOk();

        $this->getJson('/api/progress/'.self::PROGRESS_ID)
            ->assertOk()
            ->assertJsonPath('steps', [
                'start',
                'get_bean_profile',
                'get_brew_history',
                'get_grind_setting',
                'calculate_brew_ratio',
                'writing',
            ])
            ->assertJsonPath('data.coffee_grams', 18.8)
            ->assertJsonPath('data.water_ml', 300)
            ->assertJsonPath('data.ratio', '1:16');
    }

    public function test_the_record_holds_only_the_numbers_the_animation_shows(): void
    {
        $this->fakeThreeTurns();

        $this->postJson('/api/recipes/generate', self::SETUP + ['progress_id' => self::PROGRESS_ID]);

        $data = $this->getJson('/api/progress/'.self::PROGRESS_ID)->json('data');

        $this->assertEqualsCanonicalizing(
            ['recommended_temp_c', 'clicks_label', 'coffee_grams', 'water_ml', 'brew_water_ml', 'ice_grams', 'ratio'],
            array_keys($data),
        );
    }

    public function test_an_unknown_id_has_no_steps_yet(): void
    {
        $this->getJson('/api/progress/'.self::PROGRESS_ID)
            ->assertOk()
            ->assertExactJson(['steps' => [], 'data' => []]);
    }

    public function test_a_malformed_progress_id_is_refused(): void
    {
        $this->getJson('/api/progress/short')->assertNotFound();
        $this->getJson('/api/progress/'.str_repeat('a', 65))->assertNotFound();

        $this->postJson('/api/recipes/generate', self::SETUP + ['progress_id' => 'has spaces and is long enough'])
            ->assertUnprocessable();
    }

    public function test_without_a_progress_id_nothing_is_recorded(): void
    {
        $this->fakeThreeTurns();

        $this->postJson('/api/recipes/generate', self::SETUP)->assertOk();

        $this->assertNull(Cache::get('recipe-progress:'.self::PROGRESS_ID));
    }

    public function test_progress_polling_has_its_own_rate_limit(): void
    {
        // 30 polls, the whole allowance of the shared limiter, and then a recipe.
        for ($i = 0; $i < 30; $i++) {
            $this->getJson('/api/progress/'.self::PROGRESS_ID)->assertOk();
        }

        $this->fakeThreeTurns();
        $this->postJson('/api/recipes/generate', self::SETUP)->assertOk();
    }

    public function test_fresh_beans_get_a_cooler_profile_and_a_longer_bloom(): void
    {
        $this->fakeThreeTurns();

        $this->postJson('/api/recipes/generate', self::SETUP + ['roasted_on' => '2026-12-24'])
            ->assertOk()
            ->assertJsonPath('recipe.roast_freshness.days', 2)
            ->assertJsonPath('recipe.roast_freshness.stage', 'very_fresh')
            ->assertJsonPath('recipe.roast_freshness.bloom_seconds', 50);

        $profile = $this->sentProfile();
        // Colombia washed medium is 93 °C; fresh beans one cooler.
        $this->assertSame(92, $profile['recommended_temp_c']);
        $this->assertSame(2, $profile['roast_freshness']['days']);
        $this->assertStringContainsString('50 seconds', $profile['roast_freshness']['guidance']);

        // The prompt says so too, and the date is kept with the brew.
        Http::assertSent(fn ($request) => str_contains(
            data_get($request->data(), 'contents.0.parts.0.text', ''),
            'Roasted 2 days ago',
        ));
        $this->assertSame('2026-12-24', Brew::first()->setup['roasted_on']);
    }

    public function test_stale_beans_are_ground_finer_whatever_the_model_asks(): void
    {
        $this->fakeThreeTurns();

        $this->postJson('/api/recipes/generate', self::SETUP + ['roasted_on' => '2026-10-01'])
            ->assertOk()
            ->assertJsonPath('recipe.roast_freshness.grind_shift', 'finer');

        // The model asked for 'none'; the guard sent the grinder 'finer'.
        Http::assertSent(function ($request) {
            foreach (data_get($request->data(), 'contents', []) as $turn) {
                foreach ($turn['parts'] ?? [] as $part) {
                    if (($part['functionResponse']['name'] ?? null) === 'get_grind_setting') {
                        return $part['functionResponse']['response']['adjustment'] === 'finer';
                    }
                }
            }

            return false;
        });

        $this->assertSame(95, $this->sentProfile()['recommended_temp_c']);
    }

    public function test_beans_at_their_peak_change_nothing(): void
    {
        $this->fakeThreeTurns();

        $this->postJson('/api/recipes/generate', self::SETUP + ['roasted_on' => '2026-12-12'])
            ->assertOk()
            ->assertJsonPath('recipe.roast_freshness.stage', 'peak');

        $this->assertSame(93, $this->sentProfile()['recommended_temp_c']);
    }

    public function test_without_a_roast_date_the_recipe_is_unchanged(): void
    {
        $this->fakeThreeTurns();

        $this->postJson('/api/recipes/generate', self::SETUP)
            ->assertOk()
            ->assertJsonMissingPath('recipe.roast_freshness');

        $this->assertArrayNotHasKey('roast_freshness', $this->sentProfile());
    }

    public function test_the_roast_date_is_validated(): void
    {
        foreach (['2026-12-28', '2014-06-01', '24/12/2026', 'yesterday'] as $date) {
            $this->postJson('/api/recipes/generate', self::SETUP + ['roasted_on' => $date])
                ->assertUnprocessable()
                ->assertJsonStructure(['fields' => ['roasted_on']]);
        }
    }
}
