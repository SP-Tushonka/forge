<?php

declare(strict_types=1);

namespace App\Support\Stats;

use App\Enums\SiteStatsFigure;
use App\Enums\StatsSubject;
use App\Models\SiteDailyStat;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Stores one UTC day of site totals. A figure is replaced on all lines or on none: today and yesterday take any total
 * that is at least the stored one, older days only a higher one. A deleted mod or a changed SPT range therefore can't
 * lower a past day's total, and days before yesterday keep their split unless the total rises.
 */
final class SiteStatsWriter
{
    /**
     * Cloudflare returns sampled views for older days, so a smaller rise than this can be noise.
     */
    public const float SAMPLED_VIEWS_MIN_RISE = 0.25;

    /**
     * @param  array<value-of<SiteStatsFigure>, array<int, int>>  $figures  Figure => line => count
     */
    public function write(StatsSubject $kind, CarbonImmutable $day, array $figures): bool
    {
        $date = $day->utc()->toDateString();
        $isRecent = $date >= CarbonImmutable::now('UTC')->subDay()->toDateString();

        return DB::transaction(function () use ($kind, $date, $isRecent, $figures): bool {
            $stored = $this->storedLines($kind, $date);
            $upserts = [];
            $emptyLines = [];

            foreach ($this->merge($stored, $figures, $isRecent) as $line => $counts) {
                if (array_sum($counts) === 0) {
                    $emptyLines[] = $line;
                } elseif ($counts !== ($stored[$line] ?? null)) {
                    $upserts[] = [...$counts, 'date' => $date, 'kind' => $kind->value, 'spt_line' => $line];
                }
            }

            if ($upserts !== []) {
                SiteDailyStat::query()->upsert($upserts, ['date', 'kind', 'spt_line'], array_column(SiteStatsFigure::cases(), 'value'));
            }

            $deleted = $emptyLines === []
                ? 0
                : SiteDailyStat::query()->where('date', $date)->where('kind', $kind)->whereIn('spt_line', $emptyLines)->delete();

            return $upserts !== [] || $deleted > 0;
        }, attempts: 3);
    }

    /**
     * @return array<int, array<string, int>> Line => figure => count
     */
    private function storedLines(StatsSubject $kind, string $date): array
    {
        $lines = [];

        foreach (SiteDailyStat::query()->where('date', $date)->where('kind', $kind)->get() as $row) {
            foreach (SiteStatsFigure::cases() as $figure) {
                $lines[$row->spt_line][$figure->value] = Arr::integer($row->attributesToArray(), $figure->value);
            }
        }

        return $lines;
    }

    /**
     * @param  array<int, array<string, int>>  $stored
     * @param  array<value-of<SiteStatsFigure>, array<int, int>>  $figures
     * @return array<int, array<string, int>> Line => figure => count
     */
    private function merge(array $stored, array $figures, bool $isRecent): array
    {
        $noCounts = array_fill_keys(array_column(SiteStatsFigure::cases(), 'value'), 0);
        $merged = $stored;

        foreach (SiteStatsFigure::cases() as $figure) {
            if (! $this->replaces($figure, $stored, $figures, $isRecent)) {
                continue;
            }

            foreach (array_keys($merged) as $line) {
                $merged[$line][$figure->value] = 0;
            }

            foreach ($figures[$figure->value] as $line => $count) {
                $merged[$line] ??= $noCounts;
                $merged[$line][$figure->value] = $count;
            }
        }

        return $merged;
    }

    /**
     * @param  array<int, array<string, int>>  $stored
     * @param  array<value-of<SiteStatsFigure>, array<int, int>>  $figures
     */
    private function replaces(SiteStatsFigure $figure, array $stored, array $figures, bool $isRecent): bool
    {
        $before = array_sum(array_column($stored, $figure->value));
        $after = array_sum($figures[$figure->value]);

        return match (true) {
            // A size found later moves a file from this figure to bytes, so it follows bytes. The second half is for older
            // days whose files all have an unknown size: their bytes never rise.
            $figure === SiteStatsFigure::FilesWithoutSize => $this->replaces(SiteStatsFigure::Bytes, $stored, $figures, $isRecent)
                || ($after > $before && array_sum($figures[SiteStatsFigure::Bytes->value]) === array_sum(array_column($stored, SiteStatsFigure::Bytes->value))),
            $isRecent => $after >= $before,
            $figure === SiteStatsFigure::Views => $after > $before * (1 + self::SAMPLED_VIEWS_MIN_RISE),
            default => $after > $before,
        };
    }
}
