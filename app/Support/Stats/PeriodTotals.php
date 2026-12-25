<?php

declare(strict_types=1);

namespace App\Support\Stats;

use App\Support\DataTransferObjects\StatsRange;
use Carbon\CarbonImmutable;

/**
 * Totals and period-over-period changes from per-day counts keyed by Y-m-d.
 *
 * @phpstan-type Change array{value: int|float, absolute: bool}
 * @phpstan-type SummaryTile array{key: string, label: string, total: int, change: Change|null}
 */
final class PeriodTotals
{
    /**
     * Below this previous-period count a percentage is noise ("+300%"), so the change is shown as a plain difference.
     */
    private const int ABSOLUTE_CHANGE_BELOW = 10;

    /**
     * @param  array<string, int>  $perDay
     * @return SummaryTile
     */
    public function tile(string $key, string $label, array $perDay, StatsRange $range, bool $comparable): array
    {
        [$currentFrom, $currentTo] = $range->currentWindow();
        [$previousFrom, $previousTo] = $range->previousWindow();

        return [
            'key' => $key,
            'label' => $label,
            'total' => $this->sumBetween($perDay, $range->start(), $range->end()),
            'change' => $comparable
                ? $this->change($this->sumBetween($perDay, $currentFrom, $currentTo), $this->sumBetween($perDay, $previousFrom, $previousTo))
                : null,
        ];
    }

    /**
     * @return Change
     */
    public function change(int $current, int $previous): array
    {
        if ($previous < self::ABSOLUTE_CHANGE_BELOW) {
            return ['value' => $current - $previous, 'absolute' => true];
        }

        return ['value' => round(($current - $previous) / $previous * 100, 1), 'absolute' => false];
    }

    /**
     * @param  array<string, int>  $perDay
     */
    public function sumBetween(array $perDay, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $sum = 0;

        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            $sum += $perDay[$day->toDateString()] ?? 0;
        }

        return $sum;
    }
}
