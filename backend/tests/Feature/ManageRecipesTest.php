<?php

namespace Tests\Feature;

use App\Models\Brew;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Renaming, pinning, un-sharing and deleting recipes — owner only. */
class ManageRecipesTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'AbCdEfGhIjKlMnOpQrStUvWx';

    private function brew(array $overrides = []): Brew
    {
        return Brew::create(array_merge([
            'client_id' => 'owner', 'method' => 'V60', 'roast' => 'Medium', 'origin' => 'Kenya',
            'process' => 'Washed', 'amount_ml' => 300, 'taste' => 'Balanced',
            'recipe' => ['coffee_grams' => 18, 'water_ml' => 300, 'steps' => []],
        ], $overrides));
    }

    public function test_renaming_does_not_share(): void
    {
        $id = $this->brew()->id;

        $this->patchJson("/api/brews/{$id}", ['client_id' => 'owner', 'name' => '  قهوة   الصباح '])
            ->assertOk()->assertExactJson(['name' => 'قهوة الصباح', 'favourite' => false]);

        $this->assertNull(Brew::find($id)->share_token);
    }

    public function test_renaming_a_shared_recipe_keeps_its_link(): void
    {
        $id = $this->brew(['share_token' => self::TOKEN, 'recipe_name' => 'Old'])->id;

        $this->patchJson("/api/brews/{$id}", ['client_id' => 'owner', 'name' => 'New'])->assertOk();

        $this->getJson('/api/shared/'.self::TOKEN)->assertOk()->assertJsonPath('shared.name', 'New');
    }

    public function test_bad_names_are_rejected(): void
    {
        $id = $this->brew()->id;

        foreach (['', '   ', str_repeat('x', 61), "a\u{202E}b", null] as $name) {
            $this->patchJson("/api/brews/{$id}", ['client_id' => 'owner', 'name' => $name])->assertUnprocessable();
        }
    }

    public function test_favourites_come_first_and_survive_the_fifty_limit(): void
    {
        $oldest = $this->brew()->id;
        foreach (range(1, 55) as $i) {
            $this->brew();
        }

        $this->patchJson("/api/brews/{$oldest}", ['client_id' => 'owner', 'favourite' => true])->assertOk();

        $brews = $this->getJson('/api/brews?client_id=owner')->assertOk()->json('brews');
        $this->assertCount(50, $brews);
        $this->assertSame($oldest, $brews[0]['id']);
        $this->assertTrue($brews[0]['favourite']);
        $this->assertFalse($brews[1]['favourite']);

        $this->patchJson("/api/brews/{$oldest}", ['client_id' => 'owner', 'favourite' => false])->assertOk();
        $this->assertFalse(Brew::find($oldest)->is_favourite);
    }

    public function test_unsharing_kills_the_link_and_resharing_never_revives_it(): void
    {
        $id = $this->brew(['share_token' => self::TOKEN, 'recipe_name' => 'Mine'])->id;
        $copy = $this->postJson('/api/shared/'.self::TOKEN.'/save', ['client_id' => 'friend'])->json('brew_id');

        $this->deleteJson("/api/brews/{$id}/share", ['client_id' => 'owner'])->assertOk();

        $this->getJson('/api/shared/'.self::TOKEN)->assertNotFound();
        $this->postJson('/api/shared/'.self::TOKEN.'/save', ['client_id' => 'late'])->assertNotFound();
        $this->getJson("/api/brews/{$copy}?client_id=friend")->assertOk();

        $token = $this->postJson("/api/brews/{$id}/share", ['client_id' => 'owner', 'name' => 'Mine'])->json('share_token');
        $this->assertNotSame(self::TOKEN, $token);
        $this->getJson('/api/shared/'.self::TOKEN)->assertNotFound();
    }

    public function test_deleting_removes_the_recipe_and_its_link(): void
    {
        $id = $this->brew(['share_token' => self::TOKEN, 'recipe_name' => 'Mine'])->id;
        $other = $this->brew()->id;

        $this->deleteJson("/api/brews/{$id}", ['client_id' => 'owner'])->assertOk();

        $this->getJson("/api/brews/{$id}?client_id=owner")->assertNotFound();
        $this->getJson('/api/shared/'.self::TOKEN)->assertNotFound();
        $this->assertNotNull(Brew::find($other));
    }

    public function test_nobody_else_can_change_or_delete_it(): void
    {
        $id = $this->brew(['share_token' => self::TOKEN, 'recipe_name' => 'Mine'])->id;

        foreach ([['client_id' => 'stranger'], []] as $who) {
            $this->patchJson("/api/brews/{$id}", $who + ['name' => 'Hacked', 'favourite' => true])->assertNotFound();
            $this->deleteJson("/api/brews/{$id}/share", $who)->assertNotFound();
            $this->deleteJson("/api/brews/{$id}", $who)->assertNotFound();
        }

        $brew = Brew::find($id);
        $this->assertSame(['Mine', self::TOKEN, false], [$brew->recipe_name, $brew->share_token, $brew->is_favourite]);
    }
}
