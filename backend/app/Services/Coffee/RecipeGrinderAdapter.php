<?php

namespace App\Services\Coffee;

/**
 * Re-expresses a recipe's grind setting for a different grinder.
 *
 * A friend saving a shared recipe rarely owns the same grinder, and "38-46 on
 * the dial" means nothing on a Comandante. The grind TEXTURE ("medium-coarse")
 * is the same on any grinder, so it stays; only the number is recomputed —
 * with the same tools the agent uses, so no model call and no invented clicks.
 */
class RecipeGrinderAdapter
{
    public function __construct(
        private readonly BeanProfiler $profiler,
        private readonly GrinderCalibrator $calibrator,
    ) {}

    /**
     * @param  array<string, mixed>  $recipe  The recipe as stored.
     * @param  array<string, mixed>  $setup  The setup it was made for.
     * @param  string  $grinder  The grinder to express it for.
     * @return array<string, mixed> The recipe with `grind_clicks` for that grinder.
     */
    public function adapt(array $recipe, array $setup, string $grinder): array
    {
        // Same grinder: leave it exactly as it was. A recipe adjusted after
        // "too sour" carries a correction the base table does not know about,
        // and recomputing would quietly throw it away.
        if ($grinder === ($setup['grinder'] ?? 'Other')) {
            return $recipe;
        }

        $profile = $this->profiler->profile([
            'origin' => $setup['origin'] ?? 'Other',
            'process' => $setup['process'] ?? 'Washed',
            'roast' => $setup['roast'] ?? 'Medium',
        ]);

        $setting = $this->calibrator->calibrate([
            'grinder' => $grinder,
            'method' => $setup['method'] ?? '',
            'adjustment' => GrinderCalibrator::adjustmentForProfile($profile),
        ]);

        // No numbers for this grinder ("Other", or no window for the method):
        // an empty setting, never the previous grinder's number, which would
        // be wrong in a way that looks right.
        $recipe['grind_clicks'] = ($setting['clicks_available'] ?? false) ? $setting['clicks_label'] : '';

        return $recipe;
    }
}
