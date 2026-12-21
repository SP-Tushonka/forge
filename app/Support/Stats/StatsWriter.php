<?php

declare(strict_types=1);

namespace App\Support\Stats;

use App\Enums\StatsSource;
use App\Enums\StatsSubject;
use App\Models\ModSptLineDailyDownload;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Reconciles one UTC day of a subject's stored stats with fresh counts from a source. Only rows whose count changed are
 * written, so the 15-minute sync doesn't rewrite (and binlog) thousands of unchanged rows. Rows the source stopped
 * reporting are removed, and each source writes only its own column of the daily totals.
 *
 * @phpstan-import-type DownloadRow from DownloadStatsCollector
 */
final class StatsWriter
{
    /**
     * Rows per upsert/delete statement, well under the 65k bound-parameter limit of MySQL and pgsql.
     */
    private const int CHUNK = 1000;

    /**
     * @param  list<DownloadRow>  $rows
     */
    public function writeDownloads(StatsSubject $subject, CarbonImmutable $day, array $rows): bool
    {
        $ownerKey = $subject->foreignKey();
        $versionKey = $subject->versionForeignKey();
        $totals = [];
        $versionTotals = [];
        $countryTotals = [];
        $lineTotals = [];
        $versions = [];
        $countries = [];
        $lines = [];

        foreach ($rows as ['version_id' => $versionId, 'subject_id' => $ownerId, 'country_code' => $country, 'spt_line' => $line, 'downloads' => $downloads]) {
            $totals[$ownerId] = ($totals[$ownerId] ?? 0) + $downloads;

            $versionTotals[$versionId] = ($versionTotals[$versionId] ?? 0) + $downloads;
            $versions[$versionId] = [$versionKey => $versionId, $ownerKey => $ownerId, 'downloads' => $versionTotals[$versionId]];

            $countryKey = $ownerId.'|'.$country;
            $countryTotals[$countryKey] = ($countryTotals[$countryKey] ?? 0) + $downloads;
            $countries[$countryKey] = [$ownerKey => $ownerId, 'country_code' => $country, 'downloads' => $countryTotals[$countryKey]];

            if ($line !== null) {
                $lineKey = $ownerId.'|'.$line;
                $lineTotals[$lineKey] = ($lineTotals[$lineKey] ?? 0) + $downloads;
                $lines[$lineKey] = [$ownerKey => $ownerId, 'spt_line' => $line, 'downloads' => $lineTotals[$lineKey]];
            }
        }

        $date = $day->toDateString();

        return DB::transaction(function () use ($subject, $date, $ownerKey, $versionKey, $versions, $countries, $lines, $totals): bool {
            $versionsChanged = $this->reconcile($subject->versionDailyModel(), $date, [$versionKey], array_values($versions));
            $countriesChanged = $this->reconcile($subject->countryDailyModel(), $date, [$ownerKey, 'country_code'], array_values($countries));
            $linesChanged = $subject === StatsSubject::Mod
                && $this->reconcile(ModSptLineDailyDownload::class, $date, [$ownerKey, 'spt_line'], array_values($lines));
            $totalsChanged = $this->syncDailyColumn($subject, $date, StatsSource::Downloads, $totals);

            return $versionsChanged || $countriesChanged || $linesChanged || $totalsChanged;
        });
    }

    /**
     * @param  array<int, int>  $views  Views per mod or addon ID; pass it through knownOnly() first.
     */
    public function writeViews(StatsSubject $subject, CarbonImmutable $day, array $views): bool
    {
        $date = $day->toDateString();

        return DB::transaction(fn (): bool => $this->syncDailyColumn($subject, $date, StatsSource::Views, $views));
    }

    /**
     * Drop IDs that no longer exist, so the foreign key never rejects a write.
     *
     * @param  array<int, int>  $counts
     * @return array<int, int>
     */
    public function knownOnly(StatsSubject $subject, array $counts): array
    {
        $known = [];

        foreach (array_chunk(array_keys($counts), self::CHUNK) as $ids) {
            foreach ($subject->model()::query()->withoutGlobalScopes()->whereKey($ids)->get(['id']) as $model) {
                $known[$model->id] = true;
            }
        }

        return array_intersect_key($counts, $known);
    }

    public function storedTotal(StatsSubject $subject, CarbonImmutable $day, StatsSource $source): int
    {
        return (int) $subject->dailyModel()::query()->where('date', $day->toDateString())->sum($source->value);
    }

    /**
     * Make a day's download rows match the fresh ones.
     *
     * @param  class-string<Model>  $model
     * @param  list<string>  $keyColumns  The columns that, with the date, identify a row.
     * @param  list<array<string, int|string>>  $fresh  The key columns, any owner column, and downloads.
     */
    private function reconcile(string $model, string $date, array $keyColumns, array $fresh): bool
    {
        $keyOf = fn (array $attributes): string => implode('|', array_map(
            fn (string $column): string => is_scalar($attributes[$column]) ? (string) $attributes[$column] : '',
            $keyColumns,
        ));

        $stored = [];

        foreach ($model::query()->where('date', $date)->get(['id', ...$keyColumns, 'downloads']) as $row) {
            $stored[$keyOf($row->getAttributes())] = $row;
        }

        $upserts = [];

        foreach ($fresh as $counts) {
            $key = $keyOf($counts);

            if (! isset($stored[$key]) || $stored[$key]->getAttribute('downloads') !== $counts['downloads']) {
                $upserts[] = [...$counts, 'date' => $date];
            }

            unset($stored[$key]);
        }

        // Whatever the fresh rows did not claim is stale.
        $staleIds = array_values(array_map(fn (Model $row): mixed => $row->getKey(), $stored));

        foreach (array_chunk($upserts, self::CHUNK) as $chunk) {
            $model::query()->upsert($chunk, [...$keyColumns, 'date'], ['downloads']);
        }

        foreach (array_chunk($staleIds, self::CHUNK) as $chunk) {
            $model::query()->whereKey($chunk)->delete();
        }

        return $upserts !== [] || $staleIds !== [];
    }

    /**
     * @param  array<int, int>  $fresh  Count per mod or addon ID.
     */
    private function syncDailyColumn(StatsSubject $subject, string $date, StatsSource $source, array $fresh): bool
    {
        $model = $subject->dailyModel();
        $ownerKey = $subject->foreignKey();
        $column = $source->value;
        $stored = [];
        $staleIds = [];

        foreach ($model::query()->where('date', $date)->get(['id', $ownerKey, 'downloads', 'views']) as $row) {
            $ownerId = $row->getAttribute($ownerKey);
            $count = $source === StatsSource::Downloads ? $row->downloads : $row->views;

            if (! is_numeric($ownerId)) {
                continue;
            }

            $stored[(int) $ownerId] = $count;

            if (! isset($fresh[(int) $ownerId]) && $count > 0) {
                $staleIds[] = $row->id;
            }
        }

        $upserts = [];

        foreach ($fresh as $ownerId => $count) {
            if (($stored[$ownerId] ?? null) !== $count) {
                $upserts[] = [$ownerKey => $ownerId, 'date' => $date, $column => $count];
            }
        }

        foreach (array_chunk($upserts, self::CHUNK) as $chunk) {
            $model::query()->upsert($chunk, [$ownerKey, 'date'], [$column]);
        }

        foreach (array_chunk($staleIds, self::CHUNK) as $chunk) {
            $model::query()->whereKey($chunk)->update([$column => 0]);
        }

        if ($staleIds !== []) {
            $model::query()->where('date', $date)->where('downloads', 0)->where('views', 0)->delete();
        }

        return $upserts !== [] || $staleIds !== [];
    }
}
