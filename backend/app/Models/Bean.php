<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One bag of coffee on a user's shelf.
 *
 * @property string $client_id
 * @property string $label What the user calls the bag
 * @property string $roaster The roastery, '' if not given
 * @property string $origin
 * @property string $process
 * @property string $roast
 * @property string $flavor_notes
 * @property Carbon|null $roasted_on
 */
class Bean extends Model
{
    protected $fillable = [
        'client_id',
        'label',
        'roaster',
        'origin',
        'process',
        'roast',
        'flavor_notes',
        'roasted_on',
    ];

    protected function casts(): array
    {
        return ['roasted_on' => 'date:Y-m-d'];
    }
}
