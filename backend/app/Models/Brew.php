<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One brewed recipe and how it turned out.
 *
 * @property string $client_id
 * @property array<string, mixed> $recipe
 * @property array<string, mixed>|null $setup The form as submitted; null on old rows
 * @property string|null $language 'ar' | 'en' — the language of the recipe prose
 * @property string|null $recipe_name What the owner called it, if anything
 * @property string|null $share_token Null until shared
 * @property string|null $saved_from The share token this brew was saved from, if any
 * @property bool $is_favourite Pinned to the top of the owner's log
 * @property string|null $feedback 'sour' | 'bitter' | 'weak' | 'strong' | 'perfect' | null
 */
class Brew extends Model
{
    use HasFactory;

    protected $fillable = [
        'client_id',
        'method',
        'roast',
        'origin',
        'process',
        'grinder',
        'amount_ml',
        'taste',
        'recipe',
        'feedback',
        'setup',
        'language',
        'recipe_name',
        'share_token',
        'saved_from',
        'is_favourite',
    ];

    protected function casts(): array
    {
        return [
            'recipe' => 'array',
            'setup' => 'array',
            'amount_ml' => 'integer',
            'is_favourite' => 'boolean',
        ];
    }

    /**
     * Everything its owner needs to reopen it. For the owner only.
     *
     * @return array<string, mixed>
     */
    public function details(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->recipe_name,
            'recipe' => $this->recipe,
            'setup' => $this->fullSetup(),
            'language' => $this->language,
            'feedback' => $this->feedback,
            // The owner's own secret, so the share link can be shown again.
            'share_token' => $this->share_token,
            'brewed_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * The submitted setup. Brews logged before it was stored get one rebuilt
     * from the older columns: incomplete, but enough to reopen.
     *
     * @return array<string, mixed>
     */
    public function fullSetup(): array
    {
        return $this->setup ?? [
            'method' => $this->method,
            'roast' => $this->roast,
            'origin' => $this->origin,
            'process' => $this->process,
            'grinder' => $this->grinder ?? 'Other',
            'amount_ml' => $this->amount_ml,
            'taste' => $this->taste,
            'serve' => 'Hot',
            'flavor_notes' => '',
            'coffee_grams' => null,
            'ice_grams' => null,
        ];
    }
}
