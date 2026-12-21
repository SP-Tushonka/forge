<?php

declare(strict_types=1);

namespace App\Support\Stats;

use App\Enums\StatsSubject;
use App\Models\ModVersion;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Counts one UTC day of mod or addon downloads from tracking_events, per version and country, and for mods per SPT line.
 * The query filters a single day on created_at and groups by columns and a JSON selector, so it needs no SQL date
 * functions and runs unchanged on every driver.
 *
 * @phpstan-type DownloadRow array{version_id: int, subject_id: int, country_code: string, spt_line: int|null, downloads: int}
 */
final class DownloadStatsCollector
{
    public const string UNKNOWN_COUNTRY = 'XX';

    /**
     * @return list<DownloadRow> The SPT line is null for addons, which have none.
     */
    public function forDay(StatsSubject $subject, CarbonImmutable $day): array
    {
        $start = $day->utc()->startOfDay();
        $version = new ($subject->versionModel());
        $versions = $version->getTable();
        $hasSptLines = $subject === StatsSubject::Mod;

        $rows = DB::table('tracking_events')
            ->join($versions, $versions.'.id', '=', 'tracking_events.visitable_id')
            ->where('tracking_events.event_name', $subject->downloadEvent()->value)
            ->where('tracking_events.visitable_type', $version->getMorphClass())
            ->where('tracking_events.created_at', '>=', $start)
            ->where('tracking_events.created_at', '<', $start->addDay())
            ->groupBy('tracking_events.visitable_id', $versions.'.'.$subject->foreignKey(), 'tracking_events.country_code')
            ->select([
                'tracking_events.visitable_id as version_id',
                $versions.'.'.$subject->foreignKey().' as subject_id',
                'tracking_events.country_code',
            ])
            ->when($hasSptLines, fn (Builder $query): Builder => $query
                ->groupBy('tracking_events.event_data->spt_line')
                ->addSelect('tracking_events.event_data->spt_line as spt_line'))
            ->selectRaw('COUNT(*) as downloads')
            ->get();

        $fallbackLines = $hasSptLines
            ? $this->defaultBuildLines(array_values($rows->reject(fn (object $row): bool => is_numeric($row->spt_line))->pluck('version_id')->unique()->all()))
            : [];

        // Blank and lowercase codes normalize onto the same key as their clean forms, so rows are merged here. pgsql pads a
        // blank char(2) to two spaces, hence the trim.
        $counts = [];

        foreach ($rows as $row) {
            $code = is_string($row->country_code) ? mb_strtoupper(mb_trim($row->country_code)) : '';
            $country = preg_match('/^[A-Z]{2}$/', $code) === 1 ? $code : self::UNKNOWN_COUNTRY;
            $versionId = $this->int($row->version_id);
            $line = null;

            if ($hasSptLines) {
                $line = is_numeric($row->spt_line) ? (int) $row->spt_line : ($fallbackLines[$versionId] ?? 0);
            }

            $key = $versionId.'|'.$country.'|'.$line;

            $counts[$key] ??= [
                'version_id' => $versionId,
                'subject_id' => $this->int($row->subject_id),
                'country_code' => $country,
                'spt_line' => $line,
                'downloads' => 0,
            ];
            $counts[$key]['downloads'] += $this->int($row->downloads);
        }

        return array_values($counts);
    }

    private function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * Events from before the builds release carry no line, so they take the one of their version's default build.
     *
     * @param  list<mixed>  $versionIds
     * @return array<int, int>
     */
    private function defaultBuildLines(array $versionIds): array
    {
        if ($versionIds === []) {
            return [];
        }

        $lines = [];

        foreach (ModVersion::query()->withoutGlobalScopes()->with('defaultBuild.sptVersions')->whereKey($versionIds)->get() as $version) {
            $lines[$version->id] = $version->defaultBuild?->sptLine() ?? 0;
        }

        return $lines;
    }
}
