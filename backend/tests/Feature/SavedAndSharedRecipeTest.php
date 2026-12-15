<?php

namespace Tests\Feature;

use App\Models\Brew;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Reopening a saved recipe, and sharing one by link.
 *
 * The privacy line is the thing to hold: a brew is visible to its owner, and to
 * anyone else only through a token the owner chose to create — and even then
 * only the parts a friend needs.
 */
class SavedAndSharedRecipeTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 'owner-browser';

    private const SETUP = [
        'method' => 'V60',
        'roast' => 'Light',
        'taste' => 'Balanced',
        'language' => 'ar',
        'origin' => 'Ethiopia',
        'process' => 'Natural',
        'grinder' => 'xBloom',
        'serve' => 'Iced',
        'coffee_grams' => 20,
        'flavor_notes' => 'peach, jasmine',
        'client_id' => self::OWNER,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['gemini.api_key' => 'test-key-not-real']);
    }

    private function recipeTurn(): array
    {
        $recipe = [
            'coffee_grams' => 20,
            'water_ml' => 320,
            'ratio' => '1:16',
            'water_temp_c' => 92,
            'grind_size' => 'medium',
            'total_time' => '3:00',
            'steps' => ['ضع الثلج.', 'صب الماء.'],
            'notes' => 'ملاحظة.',
        ];

        return ['candidates' => [[
            'content' => ['role' => 'model', 'parts' => [['text' => json_encode($recipe)]]],
        ]]];
    }

    /** Generate a real recipe through the API and return its brew id. */
    private function generate(): int
    {
        Http::fake(['*' => Http::response($this->recipeTurn())]);

        $id = $this->postJson('/api/recipes/generate', self::SETUP)->assertOk()->json('brew_id');
        $this->assertNotNull($id);

        return $id;
    }

    private function legacyBrew(string $clientId = self::OWNER): Brew
    {
        return Brew::create([
            'client_id' => $clientId,
            'method' => 'French Press',
            'roast' => 'Dark',
            'origin' => 'Brazil',
            'process' => 'Washed',
            'grinder' => null,
            'amount_ml' => 500,
            'taste' => 'Strong',
            'recipe' => ['coffee_grams' => 33, 'water_ml' => 500, 'steps' => ['Steep.']],
            'feedback' => 'bitter',
        ]);
    }

    // ---------------------------------------------------------------- reopen

    public function test_a_generated_recipe_reopens_with_its_full_setup_and_language(): void
    {
        $id = $this->generate();

        $brew = $this->getJson("/api/brews/{$id}?client_id=".self::OWNER)
            ->assertOk()
            ->json('brew');

        $this->assertSame(320, $brew['recipe']['water_ml']);
        $this->assertSame('ar', $brew['language']);

        // The parts the old columns never held: without these the form could
        // not be put back the way it was.
        $this->assertSame('Iced', $brew['setup']['serve']);
        $this->assertEquals(20, $brew['setup']['coffee_grams']);
        $this->assertSame('peach, jasmine', $brew['setup']['flavor_notes']);
        $this->assertSame('xBloom', $brew['setup']['grinder']);

        // The browser id is a column of its own; repeating it in the setup
        // would only widen where it appears.
        $this->assertArrayNotHasKey('client_id', $brew['setup']);
    }

    public function test_an_adjusted_recipe_is_saved_as_its_own_reopenable_brew(): void
    {
        $first = $this->generate();

        $second = $this->postJson('/api/recipes/adjust', self::SETUP + [
            'feedback' => 'sour',
            'recipe' => ['coffee_grams' => 20, 'water_ml' => 320, 'ratio' => '1:16',
                'water_temp_c' => 92, 'grind_size' => 'medium', 'total_time' => '3:00',
                'steps' => ['a'], 'notes' => ''],
        ])->assertOk()->json('brew_id');

        $this->assertNotSame($first, $second);
        $this->getJson("/api/brews/{$second}?client_id=".self::OWNER)->assertOk();
    }

    public function test_a_brew_logged_before_setups_were_stored_still_reopens(): void
    {
        $brew = $this->legacyBrew();

        $setup = $this->getJson("/api/brews/{$brew->id}?client_id=".self::OWNER)
            ->assertOk()
            ->json('brew.setup');

        $this->assertSame('French Press', $setup['method']);
        $this->assertSame(500, $setup['amount_ml']);
        // Unknown on an old row, so the safe defaults rather than nulls.
        $this->assertSame('Other', $setup['grinder']);
        $this->assertSame('Hot', $setup['serve']);
    }

    public function test_someone_elses_brew_is_indistinguishable_from_a_missing_one(): void
    {
        $brew = $this->legacyBrew('someone-else');

        $notYours = $this->getJson("/api/brews/{$brew->id}?client_id=".self::OWNER);
        $missing = $this->getJson('/api/brews/999999?client_id='.self::OWNER);

        $notYours->assertNotFound();
        $missing->assertNotFound();
        $this->assertSame($missing->json(), $notYours->json());
    }

    public function test_reopening_without_a_client_id_reveals_nothing(): void
    {
        $brew = $this->legacyBrew();

        $this->getJson("/api/brews/{$brew->id}")->assertNotFound();
        $this->getJson("/api/brews/{$brew->id}?client_id=".urlencode('../etc'))->assertNotFound();
    }

    public function test_the_log_lists_up_to_fifty_brews_with_their_names(): void
    {
        for ($i = 0; $i < 55; $i++) {
            $this->legacyBrew();
        }
        Brew::query()->latest('id')->first()->update(['recipe_name' => 'قهوة محمد', 'share_token' => str_repeat('a', 24)]);

        $brews = $this->getJson('/api/brews?client_id='.self::OWNER)->assertOk()->json('brews');

        $this->assertCount(50, $brews);
        $this->assertSame('قهوة محمد', $brews[0]['name']);
        $this->assertTrue($brews[0]['shared']);
        $this->assertFalse($brews[1]['shared']);
    }

    // ----------------------------------------------------------------- share

    public function test_sharing_names_the_recipe_and_returns_a_token(): void
    {
        $id = $this->generate();

        $response = $this->postJson("/api/brews/{$id}/share", [
            'client_id' => self::OWNER,
            'name' => '  قهوة   محمد  ',
        ])->assertOk();

        // Whitespace collapsed and trimmed.
        $this->assertSame('قهوة محمد', $response->json('name'));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{24}$/', $response->json('share_token'));
    }

    public function test_renaming_keeps_the_same_link(): void
    {
        $id = $this->generate();

        $first = $this->postJson("/api/brews/{$id}/share", ['client_id' => self::OWNER, 'name' => 'Morning'])
            ->json('share_token');
        $second = $this->postJson("/api/brews/{$id}/share", ['client_id' => self::OWNER, 'name' => 'Evening'])
            ->assertOk();

        // A link already sent to a friend must not break because of a rename.
        $this->assertSame($first, $second->json('share_token'));
        $this->assertSame('Evening', $second->json('name'));
    }

    public function test_only_the_owner_can_share(): void
    {
        $brew = $this->legacyBrew('someone-else');

        $this->postJson("/api/brews/{$brew->id}/share", ['client_id' => self::OWNER, 'name' => 'Mine now'])
            ->assertNotFound();

        $this->assertNull($brew->fresh()->share_token);
        $this->assertNull($brew->fresh()->recipe_name);
    }

    /** @return array<string, array{0: mixed}> */
    public static function badNames(): array
    {
        return [
            'missing' => [null],
            'blank' => ['   '],
            'too long' => [str_repeat('ق', 61)],
            'control character' => ["Coffee\x07"],
            'right-to-left override' => ["Coffee\u{202E}eeffoC"],
            'not a string' => [['nested']],
        ];
    }

    #[DataProvider('badNames')]
    public function test_a_bad_name_is_rejected(mixed $name): void
    {
        $id = $this->generate();

        $this->postJson("/api/brews/{$id}/share", ['client_id' => self::OWNER, 'name' => $name])
            ->assertStatus(422);

        $this->assertNull(Brew::find($id)->share_token, 'a rejected share must not create a link');
    }

    public function test_arabic_names_and_emoji_are_fine(): void
    {
        $id = $this->generate();

        $this->postJson("/api/brews/{$id}/share", ['client_id' => self::OWNER, 'name' => 'قهوة محمد ☕'])
            ->assertOk()
            ->assertJsonPath('name', 'قهوة محمد ☕');
    }

    // ---------------------------------------------------------------- shared

    public function test_a_friend_sees_the_recipe_but_nothing_private(): void
    {
        $id = $this->generate();
        Brew::find($id)->update(['feedback' => 'sour']);

        $token = $this->postJson("/api/brews/{$id}/share", ['client_id' => self::OWNER, 'name' => 'قهوة محمد'])
            ->json('share_token');

        $shared = $this->getJson("/api/shared/{$token}")->assertOk()->json('shared');

        $this->assertSame('قهوة محمد', $shared['name']);
        $this->assertSame(320, $shared['recipe']['water_ml']);
        $this->assertSame('ar', $shared['language']);
        $this->assertSame('Ethiopia', $shared['setup']['origin']);

        // Nothing that identifies the owner or lets the friend find more.
        $this->assertArrayNotHasKey('id', $shared);
        $this->assertArrayNotHasKey('client_id', $shared);
        $this->assertArrayNotHasKey('feedback', $shared);
        $this->assertArrayNotHasKey('share_token', $shared);
        $this->assertArrayNotHasKey('client_id', $shared['setup']);
        $this->assertArrayNotHasKey('coffee_grams', $shared['setup']);

        $raw = $this->getJson("/api/shared/{$token}")->getContent();
        $this->assertStringNotContainsString(self::OWNER, $raw);
    }

    public function test_an_unshared_recipe_has_no_link(): void
    {
        $id = $this->generate();

        $this->assertNull(Brew::find($id)->share_token);
        // Nothing the user typed is kept unless they chose to share.
        $this->assertNull(Brew::find($id)->recipe_name);
        $this->getJson('/api/shared/'.str_repeat('a', 24))->assertNotFound();
    }

    public function test_a_malformed_token_never_reaches_the_database(): void
    {
        $this->getJson('/api/shared/short')->assertNotFound();
        $this->getJson('/api/shared/'.str_repeat('a', 25))->assertNotFound();
        $this->getJson("/api/shared/aaaaaaaaaaaa'--aaaaaaaaaa")->assertNotFound();
    }

    /**
     * A friend has never entered the app's access code, so a shared link has
     * to open even when the rest of the API is locked.
     */
    public function test_a_shared_link_opens_without_the_access_code(): void
    {
        $id = $this->generate();
        $token = $this->postJson("/api/brews/{$id}/share", ['client_id' => self::OWNER, 'name' => 'x'])
            ->json('share_token');

        config(['security.access_code' => 'let-me-in-please']);

        $this->getJson("/api/shared/{$token}")->assertOk();
        // ...while the owner-only endpoints stay behind it.
        $this->getJson("/api/brews/{$id}?client_id=".self::OWNER)->assertUnauthorized();
    }

    /** The SPA has to serve the share page, not a 404. */
    public function test_the_share_page_path_is_served_by_the_spa(): void
    {
        $this->get('/r/'.str_repeat('a', 24))->assertStatus(
            is_file(public_path('app/index.html')) ? 200 : 503,
        );
    }
}
