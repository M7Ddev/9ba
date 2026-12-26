<?php

namespace App\Services\Coffee;

use Carbon\CarbonImmutable;

/**
 * How the days since roasting change a recipe.
 *
 * Fresh beans are full of carbon dioxide, which pushes water away from the
 * grounds: they need a longer bloom, and slightly cooler water keeps the cup
 * from tasting harsh. As beans age the gas is gone and so are the aromatics,
 * so the same recipe extracts less: hotter water and a finer grind make up for
 * it.
 *
 * Espresso is pressurised, so it is far more sensitive to the gas: beans need
 * about a week of rest before they pull evenly, and the windows below are
 * longer for it.
 *
 * Like the other tools, this owns the numbers. The model only explains them.
 */
class RoastFreshness
{
    /**
     * Upper bound in days (inclusive) of each stage, per brew style, and what
     * each stage changes. Null bloom means "leave the bloom to the recipe".
     */
    private const STAGES = [
        'filter' => [
            ['until' => 3, 'stage' => 'very_fresh', 'temp' => -1, 'grind' => 'none', 'bloom' => 50],
            ['until' => 21, 'stage' => 'peak', 'temp' => 0, 'grind' => 'none', 'bloom' => null],
            ['until' => 42, 'stage' => 'aging', 'temp' => 1, 'grind' => 'none', 'bloom' => 30],
            ['until' => 90, 'stage' => 'stale', 'temp' => 2, 'grind' => 'finer', 'bloom' => 25],
            ['until' => PHP_INT_MAX, 'stage' => 'old', 'temp' => 2, 'grind' => 'finer', 'bloom' => 20],
        ],
        'espresso' => [
            ['until' => 6, 'stage' => 'very_fresh', 'temp' => -1, 'grind' => 'none', 'bloom' => null],
            ['until' => 28, 'stage' => 'peak', 'temp' => 0, 'grind' => 'none', 'bloom' => null],
            ['until' => 49, 'stage' => 'aging', 'temp' => 1, 'grind' => 'none', 'bloom' => null],
            ['until' => PHP_INT_MAX, 'stage' => 'stale', 'temp' => 1, 'grind' => 'finer', 'bloom' => null],
        ],
    ];

    /** What the model is told about each stage, so it can explain the change. */
    private const NOTES = [
        'very_fresh' => 'Very freshly roasted: still releasing a lot of CO2, which pushes water away from the '
            .'grounds. Use a longer bloom and pour gently; the cup may taste a little sharp until the beans rest.',
        'peak' => 'Within the best window after roasting. No change needed.',
        'aging' => 'Past its peak: the gas is gone and some aroma has faded, so it extracts a little less. '
            .'Slightly hotter water compensates; the bloom can be shorter.',
        'stale' => 'Several weeks past roasting: aromatics have faded and it extracts noticeably less. A finer '
            .'grind and hotter water recover what is left; expect a flatter cup than the bag describes.',
        'old' => 'Months past roasting: most aromatics are gone. The recipe pushes extraction as far as is '
            .'sensible, but the flavour notes on the bag will be muted.',
    ];

    /** Espresso's very fresh stage is different advice: rest, not bloom. */
    private const ESPRESSO_FRESH_NOTE = 'Very freshly roasted for espresso: CO2 makes shots gush and channel. '
        .'Slightly cooler water helps; if possible let the beans rest until about a week after roasting.';

    /**
     * The freshness adjustments for beans roasted on $roastedOn, or null if
     * there is no usable date.
     *
     * @return array{days: int, stage: string, temp_adjust_c: int, grind_shift: string, bloom_seconds: int|null, note: string}|null
     */
    public function assess(?string $roastedOn, string $method, ?CarbonImmutable $today = null): ?array
    {
        if ($roastedOn === null || $roastedOn === '') {
            return null;
        }

        try {
            $roasted = CarbonImmutable::createFromFormat('!Y-m-d', $roastedOn);
        } catch (\Throwable) {
            return null;
        }

        if ($roasted === false) {
            return null;
        }

        $today ??= CarbonImmutable::today();
        // A date a day ahead is a time zone, not a time machine.
        $days = max(0, (int) $roasted->diffInDays($today, false));

        $style = $method === 'Espresso' ? 'espresso' : 'filter';

        foreach (self::STAGES[$style] as $stage) {
            if ($days <= $stage['until']) {
                break;
            }
        }

        return [
            'days' => $days,
            'stage' => $stage['stage'],
            'temp_adjust_c' => $stage['temp'],
            'grind_shift' => $stage['grind'],
            'bloom_seconds' => $stage['bloom'],
            'note' => $style === 'espresso' && $stage['stage'] === 'very_fresh'
                ? self::ESPRESSO_FRESH_NOTE
                : self::NOTES[$stage['stage']],
        ];
    }

    /**
     * A bean profile with the freshness adjustments applied to its numbers.
     *
     * @param  array<string, mixed>  $profile  From BeanProfiler.
     * @param  array<string, mixed>  $freshness  From assess().
     * @return array<string, mixed>
     */
    public function apply(array $profile, array $freshness): array
    {
        if (isset($profile['recommended_temp_c'])) {
            // The same SCA range the profile itself is held to.
            $profile['recommended_temp_c'] = max(90, min(96, $profile['recommended_temp_c'] + $freshness['temp_adjust_c']));
        }

        if ($freshness['grind_shift'] === 'finer') {
            // One step finer, netted against what the processing method wants.
            // GrinderCalibrator reads the words "coarser" and "finer", so the
            // cancelled case must contain neither.
            $wanted = (string) ($profile['grind_adjustment'] ?? '');
            $profile['grind_adjustment'] = match (true) {
                str_contains($wanted, 'two steps coarser') => 'one step coarser: one step back for the age of the beans',
                str_contains($wanted, 'coarser') => 'none: the age of the beans cancels the step the processing method asked for',
                default => 'one step finer, for the age of the beans',
            };
        }

        $profile['roast_freshness'] = $freshness + [
            'guidance' => $freshness['bloom_seconds'] === null
                ? 'Mention this in one short line of notes, starting with how many days ago the beans were roasted.'
                : "The bloom step MUST last {$freshness['bloom_seconds']} seconds: the next step starts at "
                    .'that time. Mention this in one short line of notes, starting with how many days ago the '
                    .'beans were roasted.',
        ];

        return $profile;
    }
}
