<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\SiteStatsFigure;
use App\Enums\StatsSubject;
use App\Models\SiteDailyStat;
use App\Support\DataTransferObjects\SiteStatsFilters;
use App\Support\DataTransferObjects\StatsRange;
use App\Support\Stats\PeriodTotals;
use App\Support\Stats\SiteUploads;
use App\Support\Stats\SptLine;
use App\Support\Stats\SptLineMap;
use App\Support\Stats\StatsState;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Number;
use stdClass;

/**
 * Builds the tiles and charts of the site-wide stats page. The counts come from the site totals. Typical file size and
 * active authors can't be added up from daily rows, so they are computed from the uploads that exist now.
 *
 * @phpstan-import-type Change from PeriodTotals
 * @phpstan-import-type SummaryTile from PeriodTotals
 * @phpstan-import-type TrafficPoint from StatsService
 *
 * @phpstan-type Series array{labels: array<string, string>, rows: list<array<string, int|float|string|null>>}
 * @phpstan-type SiteTile array{key: string, label: string, total: int, change: Change|null, display?: string, hint?: string}
 * @phpstan-type SiteReport array{
 *     summary: list<SiteTile>, uploads: Series, traffic: list<TrafficPoint>,
 *     by_line: array{downloads: Series, uploads: Series, views: Series, size: Series}|null,
 *     total_size: Series, typical_size: Series, size_unit: 'GB'|'MB', files_without_size: int,
 *     since: array{downloads: string|null, views: string|null}, addon_views_since: string|null
 * }
 * @phpstan-type Bucket array{key: string, label: string, start: CarbonImmutable, end: CarbonImmutable, partial: bool}
 * @phpstan-type SiteRow array{date: string, bucket: string|null, kind: string, line: int, figures: array<string, int>}
 * @phpstan-type FirstDays array{downloads: array<string, string>, views: array<string, string>}
 */
final readonly class SiteStatsService
{
    private const int CACHE_TTL_SECONDS = 3600;

    private const int CHART_LINES = 5;

    /**
     * Most files from before November 2025 have no known size, so above this share a change mostly measures that gap.
     */
    private const float MAX_UNKNOWN_SIZES = 0.1;

    private const array UNIT_BYTES = ['MB' => 1024 ** 2, 'GB' => 1024 ** 3];

    private const array NEW_ITEMS = [
        StatsSubject::Mod->value => ['field' => 'new_mods', 'label' => 'New mods'],
        StatsSubject::Addon->value => ['field' => 'new_addons', 'label' => 'New addons'],
    ];

    private const string SIZE_HINT = 'Total size of the files added in this period. Authors host these files elsewhere, so this is not space used on the Forge.';

    public function __construct(
        private StatsState $state,
        private SiteUploads $uploads,
        private PeriodTotals $totals,
    ) {}

    /**
     * @return list<int> Every line that has figures, newest first, Legacy last.
     */
    public function lines(): array
    {
        return array_values(SiteDailyStat::query()
            ->distinct()
            ->orderByDesc('spt_line')
            ->get(['spt_line'])
            ->map(fn (SiteDailyStat $row): int => $row->spt_line)
            ->all());
    }

    /**
     * The first day with figures for what is picked, today when there is none.
     */
    public function firstDay(?StatsSubject $kind = null, ?int $line = null): CarbonImmutable
    {
        $date = SiteDailyStat::query()
            ->when($kind instanceof StatsSubject, fn (Builder $query): Builder => $query->where('kind', $kind))
            ->when($line !== null, fn (Builder $query): Builder => $query->where('spt_line', $line))
            ->min('date');

        return (is_string($date) ? CarbonImmutable::parse($date, 'UTC') : CarbonImmutable::now('UTC'))->startOfDay();
    }

    /**
     * @return SiteReport
     */
    public function report(SiteStatsFilters $filters): array
    {
        /** @var SiteReport */
        return Cache::remember(
            sprintf('mod-stats:%d:site-report:%s', $this->state->version(), $filters->cacheKey()),
            self::CACHE_TTL_SECONDS,
            fn (): array => $this->buildReport($filters),
        );
    }

    /**
     * @return SiteReport
     */
    private function buildReport(SiteStatsFilters $filters): array
    {
        $buckets = $filters->range->buckets();
        $bucketKeys = $this->bucketKeys($buckets);
        $rows = $this->rows($filters, $bucketKeys);
        $firstDays = $this->firstDays($filters);
        $lineMap = SptLineMap::load();

        $since = [
            'downloads' => $firstDays['downloads'] === [] ? null : min($firstDays['downloads']),
            'views' => $firstDays['views'] === [] ? null : min($firstDays['views']),
        ];
        $addonViewsSince = $filters->kind instanceof StatsSubject ? null : $firstDays['views'][StatsSubject::Addon->value] ?? null;

        $totalSize = $this->sum($rows, 'bucket', SiteStatsFigure::Bytes);
        $sizeUnit = max([0, ...$totalSize]) >= self::UNIT_BYTES['GB'] ? 'GB' : 'MB';

        return [
            'summary' => $this->summary($filters, $rows, $firstDays, $lineMap),
            'uploads' => $this->uploadsSeries($filters, $buckets, $rows),
            'traffic' => $this->traffic($buckets, $rows, $since),
            'by_line' => $filters->line === null ? $this->byLine($buckets, $rows, $sizeUnit) : null,
            'total_size' => $this->series($buckets, ['value' => 'Total size'], ['value' => $this->inUnit($totalSize, $sizeUnit)]),
            'typical_size' => $this->typicalSize($filters, $buckets, $bucketKeys, $lineMap),
            'size_unit' => $sizeUnit,
            'files_without_size' => array_sum($this->sum($rows, 'bucket', SiteStatsFigure::FilesWithoutSize)),
            'since' => $since,
            'addon_views_since' => $addonViewsSince !== null && $addonViewsSince > $filters->range->start()->toDateString() ? $addonViewsSince : null,
        ];
    }

    /**
     * @param  list<Bucket>  $buckets
     * @return array<string, string> Every day in the range => key of its bucket
     */
    private function bucketKeys(array $buckets): array
    {
        $keys = [];

        foreach ($buckets as $bucket) {
            for ($day = $bucket['start']; $day->lte($bucket['end']); $day = $day->addDay()) {
                $keys[$day->toDateString()] = $bucket['key'];
            }
        }

        return $keys;
    }

    /**
     * The start of the previous period, or of the range when there is nothing to compare with.
     */
    private function comparisonStart(StatsRange $range): CarbonImmutable
    {
        return $range->hasPrevious() ? $range->previousWindow()[0] : $range->start();
    }

    /**
     * The totals of the range and the period before it. Days of that earlier period have no bucket.
     *
     * @param  array<string, string>  $bucketKeys
     * @return list<SiteRow>
     */
    private function rows(SiteStatsFilters $filters, array $bucketKeys): array
    {
        $figures = array_column(SiteStatsFigure::cases(), 'value');

        return array_values(SiteDailyStat::query()
            ->whereIn('kind', $filters->kinds())
            ->when($filters->line !== null, fn (Builder $query): Builder => $query->where('spt_line', $filters->line))
            ->whereBetween('date', [$this->comparisonStart($filters->range)->toDateString(), $filters->range->end()->toDateString()])
            ->toBase()
            ->get(['date', 'kind', 'spt_line', ...$figures])
            ->map(function (stdClass $row) use ($bucketKeys, $figures): array {
                $columns = (array) $row;
                $date = Arr::string($columns, 'date');

                return [
                    'date' => $date,
                    'bucket' => $bucketKeys[$date] ?? null,
                    'kind' => Arr::string($columns, 'kind'),
                    'line' => Arr::integer($columns, 'spt_line'),
                    'figures' => array_combine($figures, array_map(fn (string $figure): int => Arr::integer($columns, $figure), $figures)),
                ];
            })
            ->all());
    }

    /**
     * The first day with a count, per kind. A kind without any is left out.
     *
     * @return FirstDays
     */
    private function firstDays(SiteStatsFilters $filters): array
    {
        $rows = SiteDailyStat::query()
            ->whereIn('kind', $filters->kinds())
            ->groupBy('kind')
            ->select('kind')
            ->selectRaw('MIN(CASE WHEN downloads > 0 THEN date END) as downloads_since')
            ->selectRaw('MIN(CASE WHEN views > 0 THEN date END) as views_since')
            ->toBase()
            ->get();

        $firstDays = ['downloads' => [], 'views' => []];

        foreach ($rows as $row) {
            $columns = (array) $row;

            foreach (['downloads', 'views'] as $figure) {
                if ($columns[$figure.'_since'] !== null) {
                    $firstDays[$figure][Arr::string($columns, 'kind')] = Arr::string($columns, $figure.'_since');
                }
            }
        }

        return $firstDays;
    }

    /**
     * A change is only fair when everything in the total was already counted at the start of the previous period.
     *
     * @param  array<string>  $firstDays
     */
    private function comparable(array $firstDays, StatsRange $range): bool
    {
        return $range->hasPrevious() && $firstDays !== [] && max($firstDays) <= $range->previousWindow()[0]->toDateString();
    }

    /**
     * @param  list<SiteRow>  $rows
     * @param  'date'|'bucket'  $by
     * @return array<string, int>
     */
    private function sum(array $rows, string $by, SiteStatsFigure ...$figures): array
    {
        $sums = [];

        foreach ($rows as $row) {
            $key = $row[$by];

            if ($key === null) {
                continue;
            }

            foreach ($figures as $figure) {
                $sums[$key] = ($sums[$key] ?? 0) + $row['figures'][$figure->value];
            }
        }

        return $sums;
    }

    /**
     * @param  list<SiteRow>  $rows
     * @return list<SiteRow>
     */
    private function ofKind(array $rows, StatsSubject $kind): array
    {
        return array_values(array_filter($rows, fn (array $row): bool => $row['kind'] === $kind->value));
    }

    /**
     * @param  list<SiteRow>  $rows
     * @param  FirstDays  $firstDays
     * @return list<SiteTile>
     */
    private function summary(SiteStatsFilters $filters, array $rows, array $firstDays, SptLineMap $lineMap): array
    {
        $range = $filters->range;
        $uploadsComparable = $this->comparable([$this->firstDay()->toDateString()], $range);
        $tiles = [];

        foreach ($filters->kinds() as $kind) {
            ['field' => $field, 'label' => $label] = self::NEW_ITEMS[$kind->value];
            $tiles[] = $this->totals->tile($field, $label, $this->sum($this->ofKind($rows, $kind), 'date', SiteStatsFigure::NewItems), $range, $uploadsComparable);
        }

        return [
            ...$tiles,
            $this->totals->tile('updates', 'Updates', $this->sum($rows, 'date', SiteStatsFigure::Updates), $range, $uploadsComparable),
            $this->totals->tile('downloads', 'Downloads', $this->sum($rows, 'date', SiteStatsFigure::Downloads), $range, $this->comparable($firstDays['downloads'], $range)),
            $this->totals->tile('views', 'Views', $this->sum($rows, 'date', SiteStatsFigure::Views), $range, $this->comparable($firstDays['views'], $range)),
            $this->sizeTile($rows, $range, $uploadsComparable && $this->sizesKnown($rows, $range)),
            $this->authorsTile($filters, $lineMap, $uploadsComparable),
        ];
    }

    /**
     * @param  list<SiteRow>  $rows
     */
    private function sizesKnown(array $rows, StatsRange $range): bool
    {
        $uploads = $this->sum($rows, 'date', SiteStatsFigure::NewItems, SiteStatsFigure::Updates);
        $filesWithoutSize = $this->sum($rows, 'date', SiteStatsFigure::FilesWithoutSize);

        return array_all(
            [$range->currentWindow(), $range->previousWindow()],
            fn (array $window): bool => $this->totals->sumBetween($filesWithoutSize, ...$window) <= $this->totals->sumBetween($uploads, ...$window) * self::MAX_UNKNOWN_SIZES,
        );
    }

    /**
     * @param  list<SiteRow>  $rows
     * @return SiteTile
     */
    private function sizeTile(array $rows, StatsRange $range, bool $comparable): array
    {
        $tile = $this->totals->tile('size', 'Size uploaded', $this->sum($rows, 'date', SiteStatsFigure::Bytes), $range, $comparable);

        // An absolute change would show as a raw number of bytes.
        $change = $tile['change'] !== null && ! $tile['change']['absolute'] ? $tile['change'] : null;

        return [...$tile, 'change' => $change, 'display' => Number::fileSize($tile['total'], precision: 1), 'hint' => self::SIZE_HINT];
    }

    /**
     * @return SiteTile
     */
    private function authorsTile(SiteStatsFilters $filters, SptLineMap $lineMap, bool $comparable): array
    {
        $range = $filters->range;
        $from = $this->comparisonStart($range);
        $authors = [];

        foreach ($filters->kinds() as $kind) {
            $uploads = $this->uploads->itemsAndUpdates($kind, $from, $range->end(), $lineMap, $filters);
            $items = $kind->model()::query()->withoutGlobalScopes()->whereKey(array_unique(array_column($uploads, 'item_id')))->get(['id', 'owner_id']);
            $owners = [];

            foreach ($items as $item) {
                $owners[$item->id] = $item->owner_id;
            }

            foreach ($uploads as $upload) {
                if (isset($owners[$upload['item_id']])) {
                    $authors[$upload['created_at']->toDateString()][] = $owners[$upload['item_id']];
                }
            }
        }

        $countBetween = fn (CarbonImmutable $from, CarbonImmutable $to): int => count(array_unique(array_merge(...array_values(array_filter(
            $authors,
            fn (string $day): bool => $day >= $from->toDateString() && $day <= $to->toDateString(),
            ARRAY_FILTER_USE_KEY,
        )))));

        return [
            'key' => 'authors',
            'label' => 'Active authors',
            'total' => $countBetween($range->start(), $range->end()),
            'change' => $comparable ? $this->totals->change($countBetween(...$range->currentWindow()), $countBetween(...$range->previousWindow())) : null,
        ];
    }

    /**
     * @param  list<Bucket>  $buckets
     * @param  array<string, string>  $labels  Field => label
     * @param  array<string, array<string, int|float>>  $values  Field => bucket key => value
     * @param  int|null  $missing  What a bucket without a value shows.
     * @return Series
     */
    private function series(array $buckets, array $labels, array $values, ?int $missing = 0): array
    {
        $rows = [];

        foreach ($buckets as $bucket) {
            $row = ['date' => $bucket['key'], 'label' => $bucket['label']];

            foreach (array_keys($labels) as $field) {
                $row[$field] = $values[$field][$bucket['key']] ?? $missing;
            }

            $rows[] = $row;
        }

        return ['labels' => $labels, 'rows' => $rows];
    }

    /**
     * @param  list<Bucket>  $buckets
     * @param  list<SiteRow>  $rows
     * @return Series
     */
    private function uploadsSeries(SiteStatsFilters $filters, array $buckets, array $rows): array
    {
        $labels = ['updates' => 'Updates'];
        $values = ['updates' => $this->sum($rows, 'bucket', SiteStatsFigure::Updates)];

        foreach ($filters->kinds() as $kind) {
            ['field' => $field, 'label' => $label] = self::NEW_ITEMS[$kind->value];
            $labels[$field] = $label;
            $values[$field] = $this->sum($this->ofKind($rows, $kind), 'bucket', SiteStatsFigure::NewItems);
        }

        return $this->series($buckets, $labels, $values);
    }

    /**
     * @param  list<Bucket>  $buckets
     * @param  list<SiteRow>  $rows
     * @param  array{downloads: string|null, views: string|null}  $since
     * @return list<TrafficPoint>
     */
    private function traffic(array $buckets, array $rows, array $since): array
    {
        $downloads = $this->sum($rows, 'bucket', SiteStatsFigure::Downloads);
        $views = $this->sum($rows, 'bucket', SiteStatsFigure::Views);
        $points = [];

        foreach ($buckets as $bucket) {
            $end = $bucket['end']->toDateString();
            $points[] = [
                'date' => $bucket['key'],
                'label' => $bucket['label'],
                'downloads' => $since['downloads'] !== null && $end >= $since['downloads'] ? $downloads[$bucket['key']] ?? 0 : null,
                'views' => $since['views'] !== null && $end >= $since['views'] ? $views[$bucket['key']] ?? 0 : null,
                'partial' => $bucket['partial'],
                'release' => null,
            ];
        }

        return $points;
    }

    /**
     * The five newest lines of the whole table have a fixed field each, so a line keeps its colour whatever the filters.
     *
     * @param  list<Bucket>  $buckets
     * @param  list<SiteRow>  $rows
     * @param  'GB'|'MB'  $sizeUnit
     * @return array{downloads: Series, uploads: Series, views: Series, size: Series}
     */
    private function byLine(array $buckets, array $rows, string $sizeUnit): array
    {
        $newest = array_slice(array_diff($this->lines(), [SptLine::LEGACY]), 0, self::CHART_LINES);
        $fields = [];
        $labels = [];

        foreach ($newest as $position => $line) {
            $field = 'line'.($position + 1);
            $fields[$line] = $field;
            $labels[$field] = SptLine::label($line);
        }

        $labels['older'] = 'Older';
        $rowsPerField = [];

        foreach ($rows as $row) {
            $rowsPerField[$fields[$row['line']] ?? 'older'][] = $row;
        }

        $counts = fn (SiteStatsFigure ...$figures): array => array_filter(
            array_map(fn (array $fieldRows): array => $this->sum($fieldRows, 'bucket', ...$figures), $rowsPerField),
            fn (array $perBucket): bool => array_sum($perBucket) > 0,
        );
        $series = fn (array $values): array => $this->series($buckets, array_intersect_key($labels, $values), $values);

        return [
            'downloads' => $series($counts(SiteStatsFigure::Downloads)),
            'uploads' => $series($counts(SiteStatsFigure::NewItems, SiteStatsFigure::Updates)),
            'views' => $series($counts(SiteStatsFigure::Views)),
            'size' => $series(array_map(fn (array $bytes): array => $this->inUnit($bytes, $sizeUnit), $counts(SiteStatsFigure::Bytes))),
        ];
    }

    /**
     * The median, because a few files of several GB pull the average far up. Null where no file has a known size.
     *
     * @param  list<Bucket>  $buckets
     * @param  array<string, string>  $bucketKeys
     * @return Series
     */
    private function typicalSize(SiteStatsFilters $filters, array $buckets, array $bucketKeys, SptLineMap $lineMap): array
    {
        $sizes = [];

        foreach ($filters->kinds() as $kind) {
            foreach ($this->uploads->files($kind, $filters->range->start(), $filters->range->end(), $lineMap) as $file) {
                if ($file['bytes'] !== null && $filters->includesLine($file['line'])) {
                    $sizes[$bucketKeys[$file['created_at']->toDateString()]][] = $file['bytes'];
                }
            }
        }

        $medians = array_map(fn (array $bytes): int|float => collect($bytes)->median() ?? 0, $sizes);

        return $this->series($buckets, ['value' => 'Typical size'], ['value' => $this->inUnit($medians, 'MB')], missing: null);
    }

    /**
     * @param  array<string, int|float>  $bytes
     * @param  'GB'|'MB'  $unit
     * @return array<string, float>
     */
    private function inUnit(array $bytes, string $unit): array
    {
        return array_map(fn (int|float $value): float => round($value / self::UNIT_BYTES[$unit], 2), $bytes);
    }
}
