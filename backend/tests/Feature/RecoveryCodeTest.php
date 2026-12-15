<?php

namespace Tests\Feature;

use App\Models\Bean;
use App\Models\Brew;
use App\Models\RecoveryCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecoveryCodeTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_ID = '3f2b8a52-6c1e-4c7e-9a53-1b1f0c9d7e11';

    private function giveRecipe(string $clientId): void
    {
        Brew::create([
            'client_id' => $clientId, 'method' => 'V60', 'roast' => 'Medium', 'origin' => 'Yemen',
            'process' => 'Natural', 'amount_ml' => 300, 'taste' => 'Balanced',
            'recipe' => ['coffee_grams' => 18, 'steps' => ['Pour.']],
        ]);
        Bean::create([
            'client_id' => $clientId, 'label' => 'bag', 'origin' => 'Yemen', 'process' => 'Natural', 'roast' => 'Light',
        ]);
    }

    private function makeCode(string $clientId): string
    {
        return $this->postJson('/api/recovery', ['client_id' => $clientId])->assertCreated()->json('code');
    }

    private function restore(string $clientId, string $code)
    {
        return $this->postJson('/api/recovery/restore', ['client_id' => $clientId, 'code' => $code]);
    }

    public function test_a_code_opens_the_log_from_another_phone(): void
    {
        $this->giveRecipe('old-phone');
        $this->getJson('/api/recovery?client_id=old-phone')->assertExactJson(['exists' => false]);

        $code = $this->makeCode('old-phone');
        $this->assertMatchesRegularExpression('/^SABA(-[2-9A-HJKMNP-TV-Z]{4}){3}$/', $code);
        $this->getJson('/api/recovery?client_id=old-phone')->assertExactJson(['exists' => true]);

        $this->restore('new-phone', $code)->assertOk()
            ->assertExactJson(['client_id' => 'old-phone', 'recipes' => 1, 'beans' => 1]);
    }

    public function test_only_a_hash_is_stored(): void
    {
        $code = $this->makeCode('a');

        $this->assertStringNotContainsString(substr($code, 5), (string) json_encode(RecoveryCode::first()->getAttributes()));
    }

    public function test_typing_is_forgiven(): void
    {
        RecoveryCode::create(['client_id' => 'a', 'code_hash' => RecoveryCode::hash('SABA-7K2M-X9QP-4TRW')]);

        foreach (['saba-7k2m-x9qp-4trw', ' SABA 7K2M X9QP 4TRW ', '7K2MX9QP4TRW', 'SABA-٧K٢M-X٩QP-٤TRW'] as $typed) {
            $this->restore('b', $typed)->assertOk()->assertJsonPath('client_id', 'a');
        }
    }

    public function test_a_wrong_code_changes_nothing(): void
    {
        $this->giveRecipe('b');
        $this->makeCode('a');

        $this->restore('b', 'SABA-2222-2222-2222')->assertNotFound()->assertJsonPath('error', 'BAD_CODE');
        $this->restore('b', '')->assertUnprocessable();
        $this->assertSame(1, Brew::where('client_id', 'b')->count());
    }

    public function test_recipes_already_on_the_new_phone_come_along(): void
    {
        $this->giveRecipe('old');
        $this->giveRecipe('new');

        $this->restore('new', $this->makeCode('old'))->assertJsonPath('recipes', 2)->assertJsonPath('beans', 2);
        $this->assertSame(0, Brew::where('client_id', 'new')->count());
    }

    public function test_a_log_with_its_own_code_is_left_where_that_code_leads(): void
    {
        $this->giveRecipe('mine');
        $this->giveRecipe('other');
        $other = $this->makeCode('other');
        $mine = $this->makeCode('mine');

        $this->restore('mine', $other)->assertJsonPath('recipes', 1);
        $this->restore('other', $mine)->assertJsonPath('client_id', 'mine')->assertJsonPath('recipes', 1);
    }

    public function test_replacing_a_code_locks_out_whoever_used_the_old_one(): void
    {
        $this->giveRecipe('owner');
        $leaked = $this->makeCode('owner');

        // Never replaced by accident.
        $this->postJson('/api/recovery', ['client_id' => 'owner'])->assertConflict()->assertJsonPath('error', 'CODE_EXISTS');

        $new = $this->postJson('/api/recovery', ['client_id' => 'owner', 'new_client_id' => self::NEW_ID])
            ->assertCreated()->assertJsonPath('client_id', self::NEW_ID)->json('code');

        $this->restore('thief', $leaked)->assertNotFound();
        // The id a thief would have kept from using the code earlier.
        $this->getJson('/api/brews?client_id=owner')->assertExactJson(['brews' => []]);
        $this->getJson('/api/beans?client_id=owner')->assertExactJson(['beans' => []]);
        $this->restore('phone', $new)->assertJsonPath('recipes', 1)->assertJsonPath('beans', 1);
    }

    public function test_recipes_cannot_be_moved_onto_an_id_in_use(): void
    {
        $this->giveRecipe(self::NEW_ID);
        $this->makeCode('owner');

        $this->postJson('/api/recovery', ['client_id' => 'owner', 'new_client_id' => self::NEW_ID])->assertUnprocessable();
    }

    public function test_the_shared_anonymous_log_can_be_neither_claimed_nor_moved(): void
    {
        $this->giveRecipe('anonymous');

        $this->postJson('/api/recovery', ['client_id' => 'anonymous'])->assertUnprocessable();
        $this->restore('anonymous', $this->makeCode('a'))->assertUnprocessable();
    }

    public function test_guessing_is_slowed_down(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->restore('a', 'SABA-2222-2222-2222')->assertNotFound();
        }
        $this->restore('a', 'SABA-2222-2222-2222')->assertTooManyRequests();

        // Counted on its own: the rest of the app still works.
        $this->getJson('/api/brews?client_id=a')->assertOk();
    }

    public function test_the_log_carries_whole_recipes_for_offline_use(): void
    {
        $this->giveRecipe('a');
        $row = $this->getJson('/api/brews?client_id=a')->json('brews.0');

        $this->assertSame($row['details'], $this->getJson("/api/brews/{$row['id']}?client_id=a")->json('brew'));
        $this->assertSame(['Pour.'], $row['details']['recipe']['steps']);
    }

    public function test_the_service_worker_is_served_from_the_root(): void
    {
        if (! is_file(public_path('app/sw.js'))) {
            $this->get('/sw.js')->assertNotFound();

            return;
        }

        $this->get('/sw.js')->assertOk()->assertHeader('Content-Type', 'text/javascript; charset=UTF-8');
    }
}
