<?php

declare(strict_types=1);

namespace App\Support\Stats;

use App\Enums\SiteStatsFigure;
use App\Enums\StatsSubject;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Counts one UTC day of all mods or all addons per SPT line. Downloads and views come from the per-mod tables, so run it
 * after those are synced.
 */
final readonly class SiteStatsCollector
{
    public function __construct(private SiteUploads $uploads) {}

    /**
     * @return array<value-of<SiteStatsFigure>, array<int, int>> Figure => line => count
     */
    public function forDay(StatsSubject $kind, CarbonImmutable $day, SptLineMap $lines): array
    {
        $bytes = [];
        $filesWithoutSize = [];

        foreach ($this->uploads->files($kind, $day, $day, $lines) as ['line' => $line, 'bytes' => $size]) {
            if ($size === null) {
                $filesWithoutSize[$line] = ($filesWithoutSize[$line] ?? 0) + 1;
            } else {
                $bytes[$line] = ($bytes[$line] ?? 0) + $size;
            }
        }

        return [
            SiteStatsFigure::NewItems->value => array_count_values(array_column($this->uploads->items($kind, $day, $day, $lines), 'line')),
            SiteStatsFigure::Updates->value => array_count_values(array_column($this->uploads->updates($kind, $day, $day, $lines), 'line')),
            SiteStatsFigure::Downloads->value => $this->downloads($kind, $day, $lines),
            SiteStatsFigure::Views->value => $this->views($kind, $day, $lines),
            SiteStatsFigure::Bytes->value => $bytes,
            SiteStatsFigure::FilesWithoutSize->value => $filesWithoutSize,
        ];
    }

    /**
     * The stored count per version is the total. The events only decide how it is split, and what they don't cover goes
     * to the version's own line.
     *
     * @return array<int, int>
     */
    private function downloads(StatsSubject $kind, CarbonImmutable $day, SptLineMap $lines): array
    {
        $stored = $this->storedCounts(new ($kind->versionDailyModel())()->getTable(), $kind->versionForeignKey(), 'downloads', $day);

        if ($stored === []) {
            return [];
        }

        $events = $this->downloadEvents($kind, $day, $lines);
        $downloads = [];

        foreach ($stored as $versionId => $left) {
            $split = $events[$versionId] ?? [];

            // A fixed order, so a day with more events than stored downloads splits the same way on every sync.
            krsort($split);

            foreach ($split as $line => $count) {
                $given = min($count, $left);
                $downloads[$line] = ($downloads[$line] ?? 0) + $given;
                $left -= $given;
            }

            $ownLine = $lines->version($kind, $versionId, $day);
            $downloads[$ownLine] = ($downloads[$ownLine] ?? 0) + $left;
        }

        return array_filter($downloads);
    }

    /**
     * @return array<int, array<int, int>> Version ID => line => events
     */
    private function downloadEvents(StatsSubject $kind, CarbonImmutable $day, SptLineMap $lines): array
    {
        $start = $day->utc()->startOfDay();

        $groups = DB::table('tracking_events')
            ->where('event_name', $kind->downloadEvent()->value)
            ->where('visitable_type', new ($kind->versionModel())()->getMorphClass())
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $start->addDay())
            ->groupBy('visitable_id', 'event_data->spt_minor_line', 'event_data->build_id')
            ->select(['visitable_id', 'event_data->spt_minor_line as minor_line', 'event_data->build_id as build_id'])
            ->selectRaw('COUNT(*) as downloads')
            ->get();

        $events = [];

        foreach ($groups as $row) {
            $group = (array) $row;
            $versionId = Arr::integer($group, 'visitable_id');

            $line = match (true) {
                is_numeric($group['minor_line']) => (int) $group['minor_line'],
                is_numeric($group['build_id']) => $lines->build((int) $group['build_id'], $day),
                default => null,
            } ?? $lines->version($kind, $versionId, $day);

            $events[$versionId][$line] = ($events[$versionId][$line] ?? 0) + Arr::integer($group, 'downloads');
        }

        return $events;
    }

    /**
     * @return array<int, int>
     */
    private function views(StatsSubject $kind, CarbonImmutable $day, SptLineMap $lines): array
    {
        $views = [];

        foreach ($this->storedCounts(new ($kind->dailyModel())()->getTable(), $kind->foreignKey(), 'views', $day) as $itemId => $count) {
            $line = $lines->item($kind, $itemId, $day);
            $views[$line] = ($views[$line] ?? 0) + $count;
        }

        return $views;
    }

    /**
     * @return array<int, int> ID => count, without the zeros
     */
    private function storedCounts(string $table, string $key, string $column, CarbonImmutable $day): array
    {
        $counts = [];

        foreach (DB::table($table)->where('date', $day->utc()->toDateString())->where($column, '>', 0)->get([$key, $column]) as $row) {
            $counts[Arr::integer((array) $row, $key)] = Arr::integer((array) $row, $column);
        }

        return $counts;
    }
}
