<?php

namespace Tests\Feature;

use App\Models\Brew;
use App\Services\Coffee\BrewHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * "Too strong" must always come back weaker, and "too weak" stronger — whatever
 * ratio the model asks for.
 */
class StrengthCorrectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['gemini.api_key' => 'test-key-not-real']);
    }

    /** @return array<string, mixed> the adjusted recipe */
    private function adjust(string $feedback, array $toolArgs, array $recipe = [], array $setup = []): array
    {
        $recipe = array_merge([
            'coffee_grams' => 18.8, 'water_ml' => 300, 'ratio' => '1:16', 'water_temp_c' => 93,
            'grind_size' => 'medium', 'total_time' => '3:00', 'steps' => ['Pour.'], 'notes' => '',
        ], $recipe);

        $turn = fn (array $part) => ['candidates' => [['content' => ['role' => 'model', 'parts' => [$part]]]]];

        Http::fake(['*' => Http::sequence()
            ->push($turn(['functionCall' => ['name' => 'calculate_brew_ratio', 'args' => $toolArgs]]))
            ->push($turn(['text' => json_encode($recipe)]))]);

        return $this->postJson('/api/recipes/adjust', array_merge([
            'method' => 'V60', 'roast' => 'Medium', 'taste' => 'Balanced', 'language' => 'en',
            'origin' => 'Ethiopia', 'process' => 'Washed', 'feedback' => $feedback, 'recipe' => $recipe,
        ], $setup))->assertOk()->json('recipe');
    }

    /** @return array<string, array{string, array<string, mixed>, string, float}> */
    public static function corrections(): array
    {
        return [
            'strong, sensible request kept' => ['strong', ['ratio' => '1:17'], '1:17', 17.6],
            'strong, model changed nothing' => ['strong', ['ratio' => '1:16'], '1:17.6', 17.0],
            'strong, model went the wrong way' => ['strong', ['ratio' => '1:14'], '1:17.6', 17.0],
            'strong, model repeated the old dose' => ['strong', ['ratio' => '1:17', 'coffee_grams' => 18.8], '1:17', 17.6],
            'strong, beyond the range' => ['strong', ['ratio' => '1:30'], '1:18', 16.7],
            'weak, model went the wrong way' => ['weak', ['ratio' => '1:17'], '1:14.4', 20.8],
            'weak, sensible request kept' => ['weak', ['ratio' => '1:14'], '1:14', 21.4],
        ];
    }

    #[DataProvider('corrections')]
    public function test_the_ratio_moves_the_way_the_user_asked(string $feedback, array $args, string $ratio, float $dose): void
    {
        $recipe = $this->adjust($feedback, ['method' => 'V60', 'water_ml' => 300] + $args);

        $this->assertSame($ratio, $recipe['ratio']);
        $this->assertEqualsWithDelta($dose, $recipe['coffee_grams'], 0.05);
        $this->assertSame(300, $recipe['water_ml']);
    }

    public function test_too_strong_still_works_when_the_cup_was_already_past_the_usual_range(): void
    {
        // A dose the user pinned can sit outside the range; clamping back into
        // it would make "too strong" come back stronger.
        $recipe = $this->adjust(
            'strong',
            ['method' => 'V60', 'ratio' => '1:16'],
            ['coffee_grams' => 15, 'ratio' => '1:20'],
        );

        $this->assertLessThan(15, $recipe['coffee_grams']);
    }

    #[DataProvider('faults')]
    public function test_an_iced_recipe_keeps_its_ice_when_adjusted(string $feedback): void
    {
        // The model does not mention the serve style here, as happens for real.
        $recipe = $this->adjust(
            $feedback,
            ['method' => 'V60', 'water_ml' => 300, 'ratio' => '1:17'],
            ['brew_water_ml' => 180, 'ice_grams' => 120],
            ['serve' => 'Iced'],
        );

        $this->assertSame(120, (int) $recipe['ice_grams']);
        $this->assertSame(180, (int) $recipe['brew_water_ml']);
    }

    /** @return list<array{string}> */
    public static function faults(): array
    {
        return [['strong'], ['sour']];
    }

    /** @return array<string, array{string, array<string, mixed>, string}> */
    public static function grinds(): array
    {
        $comandante = ['grinder' => 'Comandante C40'];

        return [
            'strength never moves the grind' => ['strong', $comandante + ['was' => '22-28 clicks', 'says' => '10-12 clicks'], '22-28 clicks'],
            'lost setting is kept' => ['strong', $comandante + ['was' => '22-28 clicks', 'says' => ''], '22-28 clicks'],
            'sour, model grinds finer' => ['sour', $comandante + ['was' => '22-28 clicks', 'says' => '20-26 clicks'], '20-26 clicks'],
            'sour, model leaves the grind' => ['sour', $comandante + ['was' => '22-28 clicks', 'says' => '22-28 clicks'], '22-28 clicks'],
            'sour, invented number, new texture' => ['sour', $comandante + ['was' => '22-28 clicks', 'says' => '15 clicks', 'size' => 'fine'], '20-26 clicks'],
            'bitter goes coarser' => ['bitter', $comandante + ['was' => '22-28 clicks', 'says' => '', 'size' => 'coarse'], '24-30 clicks'],
            'a missing setting is worked out' => ['strong', $comandante + ['was' => '', 'says' => ''], '20-26 clicks'],
            'dial grinders too' => ['sour', ['grinder' => 'xBloom', 'was' => '38-46 on the dial', 'says' => '34-42 on the dial'], '34-42 on the dial'],
            'unlisted grinder has no number' => ['sour', ['grinder' => 'Other', 'was' => '', 'says' => '18 clicks'], ''],
        ];
    }

    #[DataProvider('grinds')]
    public function test_the_grinder_setting_survives_and_is_never_invented(string $feedback, array $case, string $expected): void
    {
        $recipe = [
            'coffee_grams' => 18.8, 'water_ml' => 300, 'ratio' => '1:16', 'water_temp_c' => 93,
            'grind_size' => 'medium', 'total_time' => '3:00', 'steps' => ['Pour.'], 'notes' => '',
        ];
        $answer = array_merge($recipe, ['grind_clicks' => $case['says'], 'grind_size' => $case['size'] ?? 'medium']);

        Http::fake(['*' => Http::response(['candidates' => [['content' => [
            'role' => 'model', 'parts' => [['text' => json_encode($answer)]],
        ]]]])]);

        $this->postJson('/api/recipes/adjust', [
            'method' => 'V60', 'roast' => 'Medium', 'taste' => 'Balanced', 'language' => 'en',
            'origin' => 'Ethiopia', 'process' => 'Washed', 'grinder' => $case['grinder'],
            'feedback' => $feedback, 'recipe' => $recipe + ['grind_clicks' => $case['was']],
        ])->assertOk()->assertJsonPath('recipe.grind_clicks', $expected);
    }

    public function test_too_strong_is_recordable_and_becomes_a_tendency(): void
    {
        foreach (range(1, 3) as $i) {
            $id = Brew::create([
                'client_id' => 'me', 'method' => 'V60', 'roast' => 'Medium', 'origin' => 'Kenya',
                'process' => 'Washed', 'amount_ml' => 300, 'taste' => 'Balanced', 'recipe' => [],
            ])->id;
            $this->postJson("/api/brews/{$id}/feedback", ['feedback' => 'strong', 'client_id' => 'me'])->assertOk();
        }

        $result = (new BrewHistory)->summarise(['client_id' => 'me']);

        $this->assertSame(3, $result['reported_strong']);
        $this->assertStringContainsString('TOO STRONG', $result['strength_tendency']);
        $this->assertNull($result['tendency']);
    }

    public function test_weak_and_strong_in_equal_measure_is_no_tendency(): void
    {
        foreach (['weak', 'weak', 'strong', 'strong'] as $feedback) {
            Brew::create([
                'client_id' => 'me', 'method' => 'V60', 'roast' => 'Medium', 'origin' => 'Kenya',
                'process' => 'Washed', 'amount_ml' => 300, 'taste' => 'Balanced', 'recipe' => [],
                'feedback' => $feedback,
            ]);
        }

        $this->assertNull((new BrewHistory)->summarise(['client_id' => 'me'])['strength_tendency']);
    }
}
