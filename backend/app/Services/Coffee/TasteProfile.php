<?php

namespace App\Services\Coffee;

use App\Models\Brew;
use Illuminate\Support\Collection;

/**
 * What this user's palate has taught us, from how their brews tasted.
 *
 * Two independent axes, each a small integer from -2 to 2:
 *
 *   extraction  +1 = they keep finding cups sour, so extract more (hotter,
 *               and finer at +2); -1 = bitter, so extract less.
 *   strength    +1 = they keep finding cups weak, so a stronger ratio;
 *               -1 = too strong, so a weaker one.
 *
 * The learning is on an absolute scale, which is what stops it swinging back
 * and forth. Every recipe records the correction it was brewed with, and a
 * rating says where the ideal lies relative to that: "sour" on a cup brewed at
 * +1 means the ideal is +2, "perfect" means +1 was right. A naive count would
 * see the perfect cups that follow a successful correction and undo it.
 *
 * Recent cups count for more than old ones, and when a roast level has enough
 * ratings of its own it gets its own profile: light roasts often need more
 * extraction than dark ones for the same person.
 *
 * Deterministic PHP, like the other tools. Gemini explains it; it does not
 * decide it.
 */
class TasteProfile
{
    /** Rated brews below which nothing is inferred. */
    public const MIN_RATED = 3;

    /** Ratings an axis needs before it moves. */
    private const MIN_AXIS = 2;

    /** How many recent rated brews to learn from. */
    private const WINDOW = 20;

    /** Each older rating weighs this much of the one after it. */
    private const DECAY = 0.85;

    private const EXTRACTION_SIGNAL = ['sour' => 1, 'bitter' => -1, 'perfect' => 0];

    private const STRENGTH_SIGNAL = ['weak' => 1, 'strong' => -1, 'perfect' => 0];

    /**
     * The learned profile for a client, overall and per roast level.
     *
     * @return array{rated: int, needed: int, extraction: int, strength: int, extraction_samples: int, strength_samples: int, by_roast: array<string, array{rated: int, extraction: int, strength: int}>}
     */
    public function learn(string $clientId): array
    {
        $brews = $clientId === '' ? collect() : Brew::query()
            ->where('client_id', $clientId)
            ->whereNotNull('feedback')
            ->latest('id')
            ->limit(self::WINDOW)
            ->get()
            // A recipe from "too sour, fix it" was corrected by the model from
            // a base we did not record, so its rating cannot be placed on the
            // scale. The rating of the cup it fixed already counts.
            ->reject(fn (Brew $brew) => filled($brew->recipe['change_summary'] ?? null))
            ->values();

        $overall = $this->infer($brews);

        // A roast overrides only the axes it has ratings for: three sour light
        // roasts say nothing about whether light roasts brew too weak, so that
        // axis keeps the overall answer.
        $byRoast = [];
        $groups = $brews->groupBy('roast');
        foreach (config('coffee.roasts') as $roast) {
            $learned = $this->infer(($groups[$roast] ?? collect())->values());
            if ($learned['rated'] < self::MIN_RATED) {
                continue;
            }

            $byRoast[$roast] = ['rated' => $learned['rated']];
            foreach (['extraction', 'strength'] as $axis) {
                $byRoast[$roast][$axis] = $learned["{$axis}_samples"] >= self::MIN_AXIS
                    ? $learned[$axis]
                    : $overall[$axis];
            }
        }

        return $overall + [
            'needed' => self::MIN_RATED,
            // The ratings it learned from, so the panel can show its working.
            'counts' => $brews->countBy('feedback')->all(),
            'by_roast' => $byRoast,
        ];
    }

    /**
     * The profile to brew this roast with: its own when it has enough ratings,
     * otherwise the overall one.
     *
     * @param  array<string, mixed>  $learned  From learn().
     * @return array{extraction: int, strength: int, rated: int, scope: string}
     */
    public function forRoast(array $learned, string $roast): array
    {
        if (isset($learned['by_roast'][$roast])) {
            return $learned['by_roast'][$roast] + ['scope' => $roast];
        }

        return $this->overall($learned);
    }

    /**
     * The overall profile, across every roast; nothing until enough ratings.
     *
     * @param  array<string, mixed>  $learned  From learn().
     * @return array{extraction: int, strength: int, rated: int, scope: string}
     */
    public function overall(array $learned): array
    {
        return [
            'extraction' => $learned['rated'] >= self::MIN_RATED ? $learned['extraction'] : 0,
            'strength' => $learned['rated'] >= self::MIN_RATED ? $learned['strength'] : 0,
            'rated' => $learned['rated'],
            'scope' => 'all',
        ];
    }

    /**
     * What a profile changes in a recipe.
     *
     * Strength is left alone where it cannot act: when the user weighed the
     * dose themselves, and for espresso and moka pot, whose ratios live on a
     * different scale from the bean profile's. What is not applied is not
     * recorded either, so it does not skew the learning.
     *
     * @param  array{extraction: int, strength: int, rated: int, scope: string}  $profile
     * @return array{extraction: int, strength: int, temp_adjust_c: int, grind_shift: string, ratio_shift: float, rated: int, scope: string}
     */
    public function adjustments(array $profile, string $method, bool $dosePinned): array
    {
        $strengthApplies = ! $dosePinned && (float) config("coffee.methods.{$method}.max", 0) >= 15;
        $extraction = $profile['extraction'];
        $strength = $strengthApplies ? $profile['strength'] : 0;

        return [
            'extraction' => $extraction,
            'strength' => $strength,
            // One degree per step; only the second step reaches for the grinder.
            'temp_adjust_c' => $extraction,
            'grind_shift' => $extraction >= 2 ? 'finer' : ($extraction <= -2 ? 'coarser' : 'none'),
            // Stronger means less water per gram: half a point per step.
            'ratio_shift' => $strength === 0 ? 0.0 : -0.5 * $strength,
            'rated' => $profile['rated'],
            'scope' => $profile['scope'],
        ];
    }

    /**
     * Whether a profile changes anything at all.
     *
     * @param  array<string, mixed>  $adjustments
     */
    public static function changesAnything(array $adjustments): bool
    {
        return ($adjustments['extraction'] ?? 0) !== 0 || ($adjustments['strength'] ?? 0) !== 0;
    }

    /**
     * @param  Collection<int, Brew>  $brews  Newest first.
     * @return array{rated: int, extraction: int, strength: int, extraction_samples: int, strength_samples: int}
     */
    private function infer(Collection $brews): array
    {
        $axes = ['extraction' => [0.0, 0.0, 0], 'strength' => [0.0, 0.0, 0]];

        foreach ($brews as $index => $brew) {
            $weight = self::DECAY ** $index;
            $applied = $brew->recipe['taste_profile'] ?? [];

            foreach (['extraction' => self::EXTRACTION_SIGNAL, 'strength' => self::STRENGTH_SIGNAL] as $axis => $signals) {
                if (! array_key_exists($brew->feedback, $signals)) {
                    continue; // a weak cup says nothing about extraction, and so on
                }

                $estimate = (int) ($applied[$axis] ?? 0) + $signals[$brew->feedback];
                $axes[$axis][0] += $weight * $estimate;
                $axes[$axis][1] += $weight;
                $axes[$axis][2]++;
            }
        }

        $level = function (array $axis) use ($brews): int {
            [$sum, $weight, $samples] = $axis;
            if ($brews->count() < self::MIN_RATED || $samples < self::MIN_AXIS) {
                return 0;
            }

            return (int) max(-2, min(2, round($sum / $weight)));
        };

        // Where each axis leans before rounding, for "close to a pattern".
        $lean = fn (array $axis) => $axis[1] > 0 ? round($axis[0] / $axis[1], 2) : 0.0;

        return [
            'rated' => $brews->count(),
            'extraction' => $level($axes['extraction']),
            'strength' => $level($axes['strength']),
            'extraction_lean' => $lean($axes['extraction']),
            'strength_lean' => $lean($axes['strength']),
            'extraction_samples' => $axes['extraction'][2],
            'strength_samples' => $axes['strength'][2],
        ];
    }
}
