<?php

namespace App\Services\Coffee;

use App\Services\Gemini\GeminiAgent;

/**
 * Third tool: `get_grind_setting`.
 *
 * Turns "medium-fine, like table salt" into "22 clicks on your Comandante C40",
 * which is the difference between advice a beginner can follow and advice they
 * cannot. Click windows live in config/coffee.php.
 *
 * Like the other tools, the model is told to look the number up rather than
 * invent it — grinder click counts are exactly the kind of specific fact
 * language models are confidently wrong about.
 *
 * @see GeminiAgent where the tools are declared and dispatched.
 */
class GrinderCalibrator
{
    /**
     * The tool declaration handed to Gemini.
     *
     * @return array<string, mixed>
     */
    public function declaration(): array
    {
        return [
            'name' => 'get_grind_setting',
            'description' => 'Looks up the click / dial setting for a specific grinder and brew method. '
                .'Call this whenever the user has told you which grinder they own, so the recipe can '
                .'give a real number instead of only a description. Never invent click counts.',
            'parameters' => [
                'type' => 'OBJECT',
                'properties' => [
                    'grinder' => [
                        'type' => 'STRING',
                        'description' => 'The grinder the user owns.',
                        'enum' => array_keys(config('coffee.grinders')),
                    ],
                    'method' => [
                        'type' => 'STRING',
                        'description' => 'Brew method.',
                        'enum' => array_keys(config('coffee.methods')),
                    ],
                    'adjustment' => [
                        'type' => 'STRING',
                        'description' => 'Optional shift from the standard window, e.g. when the bean '
                            .'profile calls for a coarser grind. Defaults to "none".',
                        'enum' => ['none', 'finer', 'coarser'],
                    ],
                ],
                'required' => ['grinder', 'method'],
            ],
        ];
    }

    /**
     * Execute the tool.
     *
     * @param  array<string, mixed>  $args  Raw arguments from the model.
     * @return array<string, mixed>
     */
    public function calibrate(array $args): array
    {
        $grinderKey = (string) ($args['grinder'] ?? '');
        $methodKey = (string) ($args['method'] ?? '');
        $adjustment = (string) ($args['adjustment'] ?? 'none');

        $grinder = config("coffee.grinders.{$grinderKey}");

        // Unknown grinder, or a grinder we have no numbers for: say so plainly
        // rather than guessing a click count.
        if ($grinder === null || ($grinder['settings'] ?? []) === []) {
            return [
                'grinder' => $grinderKey !== '' ? $grinderKey : 'Other',
                'clicks_available' => false,
                'guidance' => 'No click data for this grinder. Describe the grind by texture instead '
                    .'(for example "medium-fine, like table salt") and leave grind_clicks empty.',
            ];
        }

        $window = $grinder['settings'][$methodKey] ?? null;

        if ($window === null) {
            return [
                'grinder' => $grinderKey,
                'method' => $methodKey,
                'clicks_available' => false,
                'guidance' => "No click data for {$methodKey} on this grinder. Describe the grind by "
                    .'texture instead and leave grind_clicks empty.',
            ];
        }

        // Shift the whole window when the bean profile asked for a step change.
        // Steps are floats because not every grinder is clicked: the DF54 has a
        // numbered dial read to one decimal, so 0.5 is a real adjustment.
        $step = (float) $grinder['step'];
        $shift = match ($adjustment) {
            'coarser' => $step,
            'finer' => -$step,
            default => 0.0,
        };

        // Never let a shift push the setting to zero or below.
        $min = max($step, (float) $window[0] + $shift);
        $max = max($min + $step, (float) $window[1] + $shift);

        $unit = $this->isStepless($grinder) ? 'on the dial' : 'clicks';

        return [
            'grinder' => $grinderKey,
            'method' => $methodKey,
            'adjustment' => $adjustment,
            'clicks_available' => true,
            // Numbers stay numbers; only the label is formatted for display.
            // Floats because a stepless grinder like the DF54 is set to 4.5.
            'clicks_min' => $min,
            'clicks_max' => $max,
            'clicks_label' => $this->format($min).'-'.$this->format($max).' '.$unit,
            'grinder_note' => $grinder['note'],
            'guidance' => 'Put this range in the `grind_clicks` field verbatim, and still describe the '
                .'texture in `grind_size`. Tell the user it is a starting point to dial in from.',
        ];
    }

    /**
     * A setting moved one step from where it is, e.g. "38-46 on the dial" ->
     * "34-42 on the dial". Relative to the recipe the user actually brewed, not
     * to the standard window, so repeated corrections add up.
     *
     * @param  'finer'|'coarser'  $direction
     * @return string|null Null if the grinder or the label is not one we know.
     */
    public function shiftLabel(string $label, string $grinderKey, string $direction): ?string
    {
        $grinder = config("coffee.grinders.{$grinderKey}");

        if (($grinder['settings'] ?? []) === []
            || preg_match('/^(\d+(?:\.\d+)?)-(\d+(?:\.\d+)?) (clicks|on the dial)$/', trim($label), $match) !== 1) {
            return null;
        }

        $step = (float) $grinder['step'];
        $shift = $direction === 'finer' ? -$step : $step;

        $min = max($step, (float) $match[1] + $shift);
        $max = max($min + $step, (float) $match[2] + $shift);

        return $this->format($min).'-'.$this->format($max).' '.$match[3];
    }

    /**
     * The grind adjustment a bean profile calls for: 'coarser', 'finer' or
     * 'none'. The processing method decides this, not the model or the user —
     * naturals extract fast and need coarser, whoever is asking.
     *
     * Shared by the agent's grind guard and by adapting a saved recipe to a
     * different grinder, so the two can never disagree.
     *
     * @param  array<string, mixed>  $profile  A get_bean_profile result.
     */
    public static function adjustmentForProfile(array $profile): string
    {
        $offset = self::offsetOf($profile);

        return $offset > 0 ? 'coarser' : ($offset < 0 ? 'finer' : 'none');
    }

    /**
     * The profile's grind shift in steps: positive coarser, negative finer.
     *
     * The processing method states it in words; the age of the beans and the
     * user's palate then add whole steps to it (shiftGrind), and the total is
     * kept in `grind_offset` so the shifts add up rather than overwrite.
     *
     * @param  array<string, mixed>  $profile
     */
    public static function offsetOf(array $profile): int
    {
        if (isset($profile['grind_offset'])) {
            return (int) $profile['grind_offset'];
        }

        $wanted = (string) ($profile['grind_adjustment'] ?? '');

        return match (true) {
            str_contains($wanted, 'two steps coarser') => 2,
            str_contains($wanted, 'coarser') => 1,
            str_contains($wanted, 'finer') => -1,
            default => 0,
        };
    }

    /**
     * A profile with its grind moved by $steps (negative = finer), with the
     * total restated in words for the model.
     *
     * @param  array<string, mixed>  $profile
     * @return array<string, mixed>
     */
    public static function shiftGrind(array $profile, int $steps, string $reason): array
    {
        if ($steps === 0) {
            return $profile;
        }

        $offset = self::offsetOf($profile) + $steps;
        $profile['grind_offset'] = $offset;

        $total = match (true) {
            $offset >= 2 => 'two steps coarser',
            $offset === 1 => 'one step coarser',
            $offset === 0 => 'standard (no shift)',
            $offset === -1 => 'one step finer',
            default => 'two steps finer',
        };
        $profile['grind_adjustment'] = trim(($profile['grind_adjustment'] ?? '').'; '.$reason.': now '.$total, '; ');

        return $profile;
    }

    /**
     * A grinder set by reading a number rather than counting detents: either a
     * continuous dial (step under 1) or one flagged `dial`, like the xBloom,
     * whose setting is a number in an app. Saying "4.5 clicks" or "36 clicks"
     * to someone with either of these is meaningless.
     */
    private function isStepless(array $grinder): bool
    {
        return ($grinder['dial'] ?? false) || ((float) $grinder['step']) < 1.0;
    }

    /** 5.0 -> "5", 4.5 -> "4.5" — no trailing zeros on whole numbers. */
    private function format(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');
    }
}
