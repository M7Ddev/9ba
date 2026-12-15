<?php

namespace Tests\Feature;

use App\Models\Brew;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * What makes a shared link work for the friend who receives it:
 * a readable preview in the chat app, and saving the recipe to their own log
 * with the grind expressed for their own grinder.
 */
class ShareGrowthTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 'owner-browser';

    private const FRIEND = 'friend-browser';

    private const TOKEN = 'AbCdEfGhIjKlMnOpQrStUvWx';

    private string $index;

    protected function setUp(): void
    {
        parent::setUp();

        // A stand-in for the built index.html, shaped like the real one.
        $this->index = tempnam(sys_get_temp_dir(), 'spa');
        file_put_contents($this->index, "<!doctype html>\n<html lang=\"ar\" dir=\"rtl\">\n  <head>\n"
            ."    <meta charset=\"UTF-8\" />\n    <title>صَبّة</title>\n  </head>\n"
            ."  <body><div id=\"root\"></div></body>\n</html>\n");
        config(['app.spa_index' => $this->index]);
    }

    protected function tearDown(): void
    {
        @unlink($this->index);
        parent::tearDown();
    }

    private function sharedBrew(array $overrides = []): Brew
    {
        return Brew::create(array_merge([
            'client_id' => self::OWNER,
            'method' => 'V60',
            'roast' => 'Medium',
            'origin' => 'Ethiopia',
            'process' => 'Natural',
            'grinder' => 'xBloom',
            'amount_ml' => 300,
            'taste' => 'Balanced',
            'recipe' => [
                'coffee_grams' => 18.2, 'water_ml' => 300, 'ice_grams' => 0,
                'water_temp_c' => 93, 'ratio' => '1:16.5', 'grind_size' => 'medium-coarse',
                'grind_clicks' => '38-46 on the dial', 'steps' => ['Bloom.', 'Pour.'],
            ],
            'setup' => [
                'method' => 'V60', 'roast' => 'Medium', 'taste' => 'Balanced',
                'origin' => 'Ethiopia', 'process' => 'Natural', 'grinder' => 'xBloom',
                'serve' => 'Hot', 'amount_ml' => 300,
            ],
            'language' => 'ar',
            'recipe_name' => 'قهوة محمد ☕',
            'share_token' => self::TOKEN,
            'feedback' => 'perfect',
        ], $overrides));
    }

    private function save(array $body = []): TestResponse
    {
        return $this->postJson('/api/shared/'.self::TOKEN.'/save', array_merge(['client_id' => self::FRIEND], $body));
    }

    // ----------------------------------------------------------- link preview

    public function test_a_recipe_link_carries_its_name_and_numbers_for_chat_previews(): void
    {
        $this->sharedBrew();

        $html = $this->get('/r/'.self::TOKEN)->assertOk()->assertHeader('Cache-Control')->getContent();

        $this->assertStringContainsString('<title>قهوة محمد ☕ — وصفة من صَبّة</title>', $html);
        $this->assertStringContainsString('<meta property="og:title" content="قهوة محمد ☕ — وصفة من صَبّة" />', $html);
        $this->assertStringContainsString(
            '<meta property="og:description" content="18.2 جم قهوة · 300 مل ماء · 93°م — V60 · xBloom · إثيوبيا" />',
            $html,
        );
        // Exactly one <title>, and the app still mounts.
        $this->assertSame(1, substr_count($html, '<title>'));
        $this->assertStringContainsString('<div id="root"></div>', $html);
    }

    public function test_an_english_recipe_previews_in_english_and_mentions_ice(): void
    {
        $brew = $this->sharedBrew(['language' => 'en', 'recipe_name' => "Mo's iced"]);
        // Iced: 300 total = 180 poured + 120 ice. The preview names the 180.
        $brew->update(['recipe' => array_merge($brew->recipe, ['water_ml' => 300, 'brew_water_ml' => 180, 'ice_grams' => 120])]);

        $html = $this->get('/r/'.self::TOKEN)->getContent();

        $this->assertStringContainsString('content="Mo&#039;s iced — a Sabba recipe"', $html);
        $this->assertStringContainsString('18.2 g coffee · 180 ml water · 120 g ice · 93°C — V60 · xBloom · Ethiopia', $html);
    }

    public function test_a_hostile_recipe_name_cannot_break_out_of_the_meta_tag(): void
    {
        // Validation stops < and " in new names, but the preview must not rely
        // on that: the database is not the place to trust.
        $this->sharedBrew(['recipe_name' => '"><script>alert(1)</script>']);

        $html = $this->get('/r/'.self::TOKEN)->getContent();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&quot;&gt;&lt;script&gt;', $html);
    }

    public function test_unknown_unshared_and_ordinary_pages_get_the_generic_preview(): void
    {
        $this->sharedBrew(['share_token' => null]);

        foreach (['/', '/r/'.self::TOKEN, '/r/short', '/some/page'] as $path) {
            $html = $this->get($path)->assertOk()->getContent();
            $this->assertStringContainsString('<meta property="og:title" content="صَبّة" />', $html, $path);
            $this->assertStringNotContainsString('قهوة محمد', $html, $path);
        }
    }

    public function test_a_legacy_brew_without_setup_or_language_still_previews(): void
    {
        $this->sharedBrew(['setup' => null, 'language' => null, 'grinder' => null]);

        $html = $this->get('/r/'.self::TOKEN)->assertOk()->getContent();

        $this->assertStringContainsString('content="18.2 جم قهوة · 300 مل ماء · 93°م — V60 · إثيوبيا"', $html);
    }

    // ------------------------------------------------------------------ save

    public function test_a_friend_saves_the_recipe_into_their_own_log(): void
    {
        $source = $this->sharedBrew();

        $id = $this->save()->assertOk()->json('brew_id');

        $this->assertNotSame($source->id, $id);
        $copy = Brew::findOrFail($id);
        $this->assertSame(self::FRIEND, $copy->client_id);
        $this->assertSame('قهوة محمد ☕', $copy->recipe_name);
        $this->assertSame($source->recipe, $copy->recipe);
        $this->assertSame('ar', $copy->language);

        // Theirs, private, and starting fresh: no link, no owner's rating.
        $this->assertNull($copy->share_token);
        $this->assertNull($copy->feedback);

        // It appears in their log and reopens like any recipe of theirs.
        $this->getJson('/api/brews?client_id='.self::FRIEND)->assertOk()->assertJsonPath('brews.0.id', $id);
        $this->getJson("/api/brews/{$id}?client_id=".self::FRIEND)->assertOk()->assertJsonPath('brew.setup.grinder', 'xBloom');

        // The owner's own log is untouched.
        $this->assertSame(1, Brew::where('client_id', self::OWNER)->count());
    }

    public function test_saving_for_another_grinder_recomputes_only_the_grind_number(): void
    {
        $this->sharedBrew();

        $recipe = $this->save(['grinder' => 'Comandante C40'])->assertOk()->json('recipe');

        // Comandante V60 window is 20-26 clicks; a natural shifts one step coarser.
        $this->assertSame('22-28 clicks', $recipe['grind_clicks']);
        $this->assertSame('medium-coarse', $recipe['grind_size']);
        $this->assertSame(18.2, $recipe['coffee_grams']);
        $this->assertSame(['Bloom.', 'Pour.'], $recipe['steps']);
    }

    public function test_a_grinder_without_numbers_gets_no_number_rather_than_a_wrong_one(): void
    {
        $this->sharedBrew();

        $recipe = $this->save(['grinder' => 'Other'])->assertOk()->json('recipe');

        $this->assertSame('', $recipe['grind_clicks']);
        $this->assertSame('medium-coarse', $recipe['grind_size']);
    }

    public function test_saving_twice_updates_one_copy_and_keeps_the_friends_rating(): void
    {
        $this->sharedBrew();

        $id = $this->save()->json('brew_id');
        Brew::whereKey($id)->update(['feedback' => 'sour']);

        $again = $this->save(['grinder' => 'Comandante C40'])->assertOk()->json('brew_id');

        $this->assertSame($id, $again);
        $this->assertSame(1, Brew::where('client_id', self::FRIEND)->count());
        $copy = Brew::findOrFail($id);
        $this->assertSame('Comandante C40', $copy->grinder);
        $this->assertSame('sour', $copy->feedback);
    }

    public function test_the_owner_saving_their_own_link_gets_their_brew_not_a_copy(): void
    {
        $source = $this->sharedBrew();

        $this->save(['client_id' => self::OWNER])->assertOk()->assertJsonPath('brew_id', $source->id);

        $this->assertSame(1, Brew::count());
    }

    public function test_saving_an_unknown_link_or_with_bad_input_fails_cleanly(): void
    {
        $this->postJson('/api/shared/'.self::TOKEN.'/save', ['client_id' => self::FRIEND])
            ->assertNotFound()->assertJsonPath('error', 'NOT_FOUND');

        $this->sharedBrew();
        $this->postJson('/api/shared/'.self::TOKEN.'/save', [])->assertUnprocessable();
        $this->save(['grinder' => 'Not A Grinder'])->assertUnprocessable();
        $this->save(['client_id' => 'bad id!'])->assertUnprocessable();
        $this->postJson('/api/shared/short/save', ['client_id' => self::FRIEND])->assertNotFound();

        $this->assertSame(0, Brew::where('client_id', self::FRIEND)->count());
    }

    public function test_saving_spends_no_gemini_calls(): void
    {
        Http::fake();
        $this->sharedBrew();

        $this->save(['grinder' => 'Comandante C40'])->assertOk();

        Http::assertNothingSent();
    }
}
