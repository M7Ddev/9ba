<?php

namespace Tests\Feature;

use App\Models\Bean;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BeanShelfTest extends TestCase
{
    use RefreshDatabase;

    private const BAG = [
        'client_id' => 'owner', 'label' => 'حراز', 'origin' => 'Yemen', 'process' => 'Natural',
        'roast' => 'Light', 'flavor_notes' => 'توت', 'roasted_on' => '2026-01-05',
    ];

    public function test_a_bag_is_saved_listed_edited_and_removed_without_gemini(): void
    {
        Http::fake();

        $bean = $this->postJson('/api/beans', self::BAG)->assertCreated()->json('bean');
        $this->assertSame('2026-01-05', $bean['roasted_on']);
        $this->assertArrayNotHasKey('client_id', $bean);

        $this->getJson('/api/beans?client_id=owner')->assertOk()->assertExactJson(['beans' => [$bean]]);

        $this->patchJson("/api/beans/{$bean['id']}", ['client_id' => 'owner', 'label' => 'حراز ٢', 'roasted_on' => null])
            ->assertOk()->assertJsonPath('bean.label', 'حراز ٢')
            ->assertJsonPath('bean.roasted_on', null)->assertJsonPath('bean.origin', 'Yemen');

        $this->deleteJson("/api/beans/{$bean['id']}", ['client_id' => 'owner'])->assertOk();
        $this->assertSame(0, Bean::count());

        Http::assertNothingSent();
    }

    public function test_the_roastery_is_optional_and_survives_an_edit_that_does_not_mention_it(): void
    {
        $this->postJson('/api/beans', self::BAG)->assertCreated()->assertJsonPath('bean.roaster', '');

        $id = $this->postJson('/api/beans', [...self::BAG, 'roaster' => '  محمصة   الاختبار '])
            ->assertCreated()->assertJsonPath('bean.roaster', 'محمصة الاختبار')->json('bean.id');

        $edit = ['client_id' => 'owner', 'label' => 'حراز'];
        $this->patchJson("/api/beans/{$id}", $edit)->assertOk()->assertJsonPath('bean.roaster', 'محمصة الاختبار');
        $this->patchJson("/api/beans/{$id}", [...$edit, 'roaster' => 'أخرى'])->assertOk()->assertJsonPath('bean.roaster', 'أخرى');
        $this->patchJson("/api/beans/{$id}", [...$edit, 'roaster' => ''])->assertOk()->assertJsonPath('bean.roaster', '');
    }

    public function test_one_persons_shelf_is_invisible_to_another(): void
    {
        $id = $this->postJson('/api/beans', self::BAG)->json('bean.id');

        $this->getJson('/api/beans?client_id=stranger')->assertOk()->assertExactJson(['beans' => []]);
        $this->getJson('/api/beans')->assertUnprocessable();
        $this->patchJson("/api/beans/{$id}", ['client_id' => 'stranger', 'label' => 'x'])->assertNotFound();
        $this->deleteJson("/api/beans/{$id}", ['client_id' => 'stranger'])->assertNotFound();
        $this->assertSame('حراز', Bean::find($id)->label);
    }

    public function test_bad_input_is_rejected(): void
    {
        foreach ([
            ['label' => ''], ['label' => str_repeat('x', 61)], ['label' => "a\u{202E}b"],
            ['roaster' => str_repeat('x', 61)], ['roaster' => "a\u{202E}b"],
            ['origin' => 'Mars'], ['process' => 'Magic'], ['roast' => 'Burnt'],
            ['roasted_on' => 'yesterday'], ['roasted_on' => '2099-01-01'], ['roasted_on' => '1999-01-01'],
            ['client_id' => 'bad id!'],
        ] as $bad) {
            $this->postJson('/api/beans', array_merge(self::BAG, $bad))->assertUnprocessable();
        }

        $this->assertSame(0, Bean::count());
    }

    public function test_the_shelf_has_a_limit_per_person(): void
    {
        foreach (range(1, 30) as $i) {
            Bean::create(self::BAG);
        }

        $this->postJson('/api/beans', self::BAG)->assertConflict()->assertJsonPath('error', 'SHELF_FULL');
        $this->postJson('/api/beans', array_merge(self::BAG, ['client_id' => 'other']))->assertCreated();
    }

    public function test_the_shelf_sits_behind_the_access_code(): void
    {
        config(['security.access_code' => 'secret-code']);

        $this->getJson('/api/beans?client_id=owner')->assertUnauthorized();
        $this->postJson('/api/beans', self::BAG)->assertUnauthorized();
    }
}
