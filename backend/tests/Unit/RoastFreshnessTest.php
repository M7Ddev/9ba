<?php

namespace Tests\Unit;

use App\Services\Coffee\GrinderCalibrator;
use App\Services\Coffee\RoastFreshness;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RoastFreshnessTest extends TestCase
{
    private function assess(int $daysAgo, string $method = 'V60'): ?array
    {
        $today = CarbonImmutable::create(2026, 12, 26);

        return (new RoastFreshness)->assess($today->subDays($daysAgo)->toDateString(), $method, $today);
    }

    /** @return array<string, array{int, string, string, int, string, ?int}> */
    public static function stages(): array
    {
        return [
            'roasted today' => [0, 'V60', 'very_fresh', -1, 'none', 50],
            'last fresh day' => [3, 'V60', 'very_fresh', -1, 'none', 50],
            'first peak day' => [4, 'V60', 'peak', 0, 'none', null],
            'last peak day' => [21, 'V60', 'peak', 0, 'none', null],
            'aging' => [30, 'V60', 'aging', 1, 'none', 30],
            'stale' => [60, 'V60', 'stale', 2, 'finer', 25],
            'old' => [200, 'V60', 'old', 2, 'finer', 20],
            'espresso needs a week of rest' => [5, 'Espresso', 'very_fresh', -1, 'none', null],
            'espresso at its peak' => [10, 'Espresso', 'peak', 0, 'none', null],
            'stale espresso' => [60, 'Espresso', 'stale', 1, 'finer', null],
        ];
    }

    #[DataProvider('stages')]
    public function test_each_age_maps_to_its_stage(int $days, string $method, string $stage, int $temp, string $grind, ?int $bloom): void
    {
        $result = $this->assess($days, $method);

        $this->assertSame($days, $result['days']);
        $this->assertSame($stage, $result['stage']);
        $this->assertSame($temp, $result['temp_adjust_c']);
        $this->assertSame($grind, $result['grind_shift']);
        $this->assertSame($bloom, $result['bloom_seconds']);
        $this->assertNotSame('', $result['note']);
    }

    public function test_no_date_or_a_bad_date_means_no_adjustment(): void
    {
        $freshness = new RoastFreshness;

        $this->assertNull($freshness->assess(null, 'V60'));
        $this->assertNull($freshness->assess('', 'V60'));
        $this->assertNull($freshness->assess('not-a-date', 'V60'));
    }

    public function test_a_date_one_day_ahead_counts_as_roasted_today(): void
    {
        $today = CarbonImmutable::create(2026, 12, 26);

        $this->assertSame(0, (new RoastFreshness)->assess('2026-12-27', 'V60', $today)['days']);
    }

    public function test_the_temperature_shift_stays_inside_the_brewing_range(): void
    {
        $freshness = new RoastFreshness;

        $hot = $freshness->apply(['recommended_temp_c' => 96, 'grind_adjustment' => 'none'], $this->assess(60));
        $cool = $freshness->apply(['recommended_temp_c' => 90, 'grind_adjustment' => 'none'], $this->assess(1));

        $this->assertSame(96, $hot['recommended_temp_c']);
        $this->assertSame(90, $cool['recommended_temp_c']);
        $this->assertSame(93, $freshness->apply(['recommended_temp_c' => 94], $this->assess(1))['recommended_temp_c']);
    }

    /** @return array<string, array{string, string}> */
    public static function grindNetting(): array
    {
        return [
            'washed goes one step finer' => ['none', 'finer'],
            'a natural nets to no change' => ['one step coarser', 'none'],
            'anaerobic stays one step coarser' => ['one to two steps coarser', 'coarser'],
        ];
    }

    /** The grind guard reads the words, so what apply() writes must read right. */
    #[DataProvider('grindNetting')]
    public function test_stale_beans_shift_the_grind_one_step_finer_net_of_the_process(string $process, string $expected): void
    {
        $profile = (new RoastFreshness)->apply(['grind_adjustment' => $process], $this->assess(60));

        $this->assertSame($expected, GrinderCalibrator::adjustmentForProfile($profile));
    }

    public function test_fresh_beans_leave_the_grind_alone_and_ask_for_a_longer_bloom(): void
    {
        $profile = (new RoastFreshness)->apply(['grind_adjustment' => 'one step coarser'], $this->assess(2));

        $this->assertSame('one step coarser', $profile['grind_adjustment']);
        $this->assertStringContainsString('50 seconds', $profile['roast_freshness']['guidance']);
    }
}
