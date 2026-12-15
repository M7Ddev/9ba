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
}
