<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\StatsSource;
use App\Enums\StatsSubject;
use App\Jobs\PruneModStatsJob;
use App\Support\DataTransferObjects\SiteStatsFilters;
use App\Support\DataTransferObjects\StatsRange;
use App\Support\Stats\CountryBreakdown;
use App\Support\Stats\SiteUploads;
use App\Support\Stats\SptLineMap;
use App\Support\Stats\StatsBadges;
use App\Support\Stats\StatsState;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Builds the categories, countries and top 10 lists of the site-wide stats page. Downloads and views come from the daily
 * tables per mod and addon, which reach back 240 days and only hold what still exists.
 *
 * @phpstan-import-type Country from CountryBreakdown
 *
 * @phpstan-type TopRow array{kind: string, name: string, url: string, badges: list<string>, value: int, detail: string|null}
 * @phpstan-type Category array{title: string, uploads: int, downloads: int, views: int}
 * @phpstan-type SiteTables array{
 *     categories: list<Category>|null,
 *     countries: list<Country>,
 *     most_downloaded: list<TopRow>, most_viewed: list<TopRow>,
 *     fastest_rising: list<TopRow>|null, largest_files: list<TopRow>,
 *     window_days: int, views_window_days: int, rising_days: int
 * }
 * @phpstan-type Entry array{kind: StatsSubject, id: int, value: int, version_id: int|null}
 */
final readonly class SiteStatsTablesService
{
    private const int CACHE_TTL_SECONDS = 3600;

    private const int TOP = 10;

    /**
     * The period before it has to fit in the 240 days as well.
     */
    private const int MAX_RISING_DAYS = 120;

    private const int MIN_RISING_DAYS = 7;

    private const string UNCATEGORIZED = 'Uncategorized';

    public function __construct(
        private StatsState $state,
        private SiteUploads $uploads,
        private CountryBreakdown $countryBreakdown,
        private StatsBadges $statsBadges,
    ) {}

    /**
     * @return SiteTables
     */
    public function tables(SiteStatsFilters $filters): array
    {
        return Cache::remember(
            sprintf('mod-stats:%d:site-tables:%s', $this->state->version(), $filters->cacheKey()),
            self::CACHE_TTL_SECONDS,
            fn (): array => $this->buildTables($filters),
        );
    }

    /**
     * @return SiteTables
     */
    private function buildTables(SiteStatsFilters $filters): array
    {
        $window = $filters->range->limitedTo(PruneModStatsJob::RETENTION_DAYS);
        $lines = SptLineMap::load();
        $daysOfDownloads = $this->daysSinceStart($filters, StatsSource::Downloads);

        // Every kind shown needs a full period to compare with, so the one that started last decides.
        $risingDays = min($filters->range->days, self::MAX_RISING_DAYS, intdiv($daysOfDownloads === [] ? 0 : min($daysOfDownloads), 2) + 1);

        $downloads = [];
        $views = [];

        foreach ($filters->kinds() as $kind) {
            $downloads[$kind->value] = $this->downloads($kind, $filters, $lines, $window->start(), $window->end());
            $views[$kind->value] = $this->views($kind, $filters, $lines, $window);
        }

        return [
            'categories' => $filters->kind === StatsSubject::Addon
                ? null
                : $this->categories($filters, $lines, $downloads[StatsSubject::Mod->value] ?? [], $views[StatsSubject::Mod->value] ?? []),
            'countries' => $this->countries($filters, $window),
            'most_downloaded' => $this->mostCounted($downloads),
            'most_viewed' => $this->mostCounted($views),
            'fastest_rising' => $risingDays < self::MIN_RISING_DAYS
                ? null
                : $this->mostCounted($this->gains($filters, $lines, $filters->range->limitedTo($risingDays))),
            'largest_files' => $this->largestFiles($filters, $lines),
            'window_days' => $this->coveredDays($window, $daysOfDownloads),
            'views_window_days' => $this->coveredDays($window, $this->daysSinceStart($filters, StatsSource::Views)),
            'rising_days' => $risingDays,
        ];
    }

    /**
     * How many days ago downloads or views were first counted, for each kind that has any.
     *
     * @return list<int>
     */
    private function daysSinceStart(SiteStatsFilters $filters, StatsSource $source): array
    {
        $days = [];

        foreach ($filters->kinds() as $kind) {
            $since = $this->state->dataSince($kind, $source);

            if ($since instanceof CarbonImmutable) {
                $days[] = (int) $since->diffInDays($filters->range->end());
            }
        }

        return $days;
    }

    /**
     * The days of the window that have data, today included.
     *
     * @param  list<int>  $daysSinceStart
     */
    private function coveredDays(StatsRange $window, array $daysSinceStart): int
    {
        return $daysSinceStart === [] ? $window->days : min($window->days, max($daysSinceStart) + 1);
    }

    /**
     * The daily tables don't know which build was downloaded, so with a line picked a version counts under the one it has
     * today.
     *
     * @return array<int, int> Mod or addon ID => downloads
     */
    private function downloads(StatsSubject $kind, SiteStatsFilters $filters, SptLineMap $lines, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($filters->line === null) {
            return $this->itemTotals($kind, StatsSource::Downloads, $from, $to);
        }

        $itemKey = $kind->foreignKey();
        $versionKey = $kind->versionForeignKey();
        $downloads = [];

        foreach ($this->sums($kind->versionDailyModel(), [$versionKey, $itemKey], StatsSource::Downloads, $from, $to) as $row) {
            if ($lines->version($kind, Arr::integer($row, $versionKey), $filters->range->end()) === $filters->line) {
                $itemId = Arr::integer($row, $itemKey);
                $downloads[$itemId] = ($downloads[$itemId] ?? 0) + Arr::integer($row, 'total');
            }
        }

        return $downloads;
    }

    /**
     * With a line picked, a view counts under the line its mod or addon had that day, as in the site totals.
     *
     * @return array<int, int> Mod or addon ID => views
     */
    private function views(StatsSubject $kind, SiteStatsFilters $filters, SptLineMap $lines, StatsRange $window): array
    {
        if ($filters->line === null) {
            return $this->itemTotals($kind, StatsSource::Views, $window->start(), $window->end());
        }

        $itemKey = $kind->foreignKey();
        $views = [];

        // The map remembers every item and day it is asked about, so it is cleared after each month.
        for ($from = $window->start(); $from->lte($window->end()); $from = $next) {
            $next = $from->addMonth();
            $days = [];
            $rows = $kind->dailyModel()::query()
                ->select([$itemKey, 'date', 'views'])
                ->whereBetween('date', [$from->toDateString(), $next->subDay()->min($window->end())->toDateString()])
                ->where('views', '>', 0)
                ->toBase()
                ->cursor();

            foreach ($rows as $row) {
                $counts = (array) $row;
                $itemId = Arr::integer($counts, $itemKey);
                $date = Arr::string($counts, 'date');
                $days[$date] ??= CarbonImmutable::parse($date, 'UTC');

                if ($lines->item($kind, $itemId, $days[$date]) === $filters->line) {
                    $views[$itemId] = ($views[$itemId] ?? 0) + Arr::integer($counts, 'views');
                }
            }

            $lines->forgetDays();
        }

        return $views;
    }

    /**
     * @return array<int, int> Mod or addon ID => total
     */
    private function itemTotals(StatsSubject $kind, StatsSource $source, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $itemKey = $kind->foreignKey();
        $totals = [];

        foreach ($this->sums($kind->dailyModel(), [$itemKey], $source, $from, $to) as $row) {
            $totals[Arr::integer($row, $itemKey)] = Arr::integer($row, 'total');
        }

        return $totals;
    }

    /**
     * @param  class-string<Model>  $model
     * @param  list<string>  $groupBy
     * @return list<array<mixed>> The grouped columns and their total.
     */
    private function sums(string $model, array $groupBy, StatsSource $source, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_values($model::query()
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->where($source->value, '>', 0)
            ->groupBy($groupBy)
            ->select($groupBy)
            ->selectRaw('SUM('.$source->value.') as total')
            ->toBase()
            ->get()
            // MySQL returns a sum as a string.
            ->map(fn (stdClass $row): array => [...(array) $row, 'total' => is_numeric($row->total) ? (int) $row->total : 0])
            ->all());
    }

    /**
     * Downloads in the window compared with the same number of complete days before it, where that is an increase.
     *
     * @return array<string, array<int, int>> Kind => mod or addon ID => downloads gained
     */
    private function gains(SiteStatsFilters $filters, SptLineMap $lines, StatsRange $window): array
    {
        $gains = [];

        foreach ($filters->kinds() as $kind) {
            $previous = $this->downloads($kind, $filters, $lines, ...$window->previousWindow());

            foreach ($this->downloads($kind, $filters, $lines, ...$window->currentWindow()) as $itemId => $downloads) {
                $gain = $downloads - ($previous[$itemId] ?? 0);

                if ($gain > 0) {
                    $gains[$kind->value][$itemId] = $gain;
                }
            }
        }

        return $gains;
    }

    /**
     * @param  array<int, int>  $downloads  Mod ID => downloads
     * @param  array<int, int>  $views  Mod ID => views
     * @return list<Category>
     */
    private function categories(SiteStatsFilters $filters, SptLineMap $lines, array $downloads, array $views): array
    {
        $uploads = $this->uploads->itemsAndUpdates(StatsSubject::Mod, $filters->range->start(), $filters->range->end(), $lines, $filters);
        $titles = DB::table('mods')
            ->join('mod_categories', 'mod_categories.id', '=', 'mods.category_id')
            ->pluck('mod_categories.title', 'mods.id');
        $figures = [
            'uploads' => array_count_values(array_column($uploads, 'item_id')),
            'downloads' => $downloads,
            'views' => $views,
        ];
        $categories = [];

        foreach ($figures as $figure => $counts) {
            foreach ($counts as $modId => $count) {
                $title = $titles->get($modId);
                $title = is_string($title) ? $title : self::UNCATEGORIZED;
                $categories[$title] ??= ['title' => $title, 'uploads' => 0, 'downloads' => 0, 'views' => 0];
                $categories[$title][$figure] += $count;
            }
        }

        usort($categories, fn (array $a, array $b): int => [$b['downloads'], $a['title']] <=> [$a['downloads'], $b['title']]);

        return $categories;
    }

    /**
     * @return list<Country>
     */
    private function countries(SiteStatsFilters $filters, StatsRange $window): array
    {
        $totals = [];

        foreach ($filters->kinds() as $kind) {
            foreach ($this->sums($kind->countryDailyModel(), ['country_code'], StatsSource::Downloads, $window->start(), $window->end()) as $row) {
                $code = Arr::string($row, 'country_code');
                $totals[$code] = ($totals[$code] ?? 0) + Arr::integer($row, 'total');
            }
        }

        return $this->countryBreakdown->from($totals);
    }

    /**
     * One row per mod or addon: the largest file it got in the range.
     *
     * @return list<TopRow>
     */
    private function largestFiles(SiteStatsFilters $filters, SptLineMap $lines): array
    {
        $entries = [];

        foreach ($filters->kinds() as $kind) {
            $largest = [];

            foreach ($this->uploads->files($kind, $filters->range->start(), $filters->range->end(), $lines) as $file) {
                if ($file['bytes'] !== null && $filters->includesLine($file['line'])) {
                    $largest[$file['item_id']] = max($largest[$file['item_id']] ?? [0, 0], [$file['bytes'], $file['version_id']]);
                }
            }

            foreach ($largest as $itemId => [$bytes, $versionId]) {
                $entries[] = ['kind' => $kind, 'id' => $itemId, 'value' => $bytes, 'version_id' => $versionId];
            }
        }

        return $this->topRows($entries);
    }

    /**
     * @param  array<string, array<int, int>>  $countsPerKind  Kind => mod or addon ID => count
     * @return list<TopRow>
     */
    private function mostCounted(array $countsPerKind): array
    {
        $entries = [];

        foreach ($countsPerKind as $kind => $counts) {
            foreach ($counts as $itemId => $count) {
                $entries[] = ['kind' => StatsSubject::from($kind), 'id' => $itemId, 'value' => $count, 'version_id' => null];
            }
        }

        return $this->topRows($entries);
    }

    /**
     * The highest values, the newest ID first where they are equal.
     *
     * @param  list<Entry>  $entries
     * @return list<TopRow>
     */
    private function topRows(array $entries): array
    {
        usort($entries, fn (array $a, array $b): int => [$b['value'], $b['id']] <=> [$a['value'], $a['id']]);
        $top = array_slice($entries, 0, self::TOP);
        $rows = [];

        foreach (StatsSubject::cases() as $kind) {
            $ofKind = array_filter($top, fn (array $entry): bool => $entry['kind'] === $kind);

            if ($ofKind === []) {
                continue;
            }

            $models = $kind->model()::query()
                ->withoutGlobalScopes()
                ->whereKey(array_column($ofKind, 'id'))
                ->get(['id', 'name', 'slug', 'disabled', 'published_at', ...($kind === StatsSubject::Addon ? ['detached_at'] : [])])
                ->keyBy('id');
            $versions = $this->versionNumbers($kind, array_values(array_filter(array_column($ofKind, 'version_id'))));

            foreach ($ofKind as $position => $entry) {
                $model = $models->get($entry['id']);

                // Deleted since it was counted.
                if ($model === null) {
                    continue;
                }

                $rows[$position] = [
                    'kind' => $kind->value,
                    'name' => $model->name,
                    'url' => $kind->statsUrl($model->id, $model->slug),
                    'badges' => $this->statsBadges->for($model),
                    'value' => $entry['value'],
                    'detail' => $versions[$entry['version_id'] ?? 0] ?? null,
                ];
            }
        }

        ksort($rows);

        return array_values($rows);
    }

    /**
     * @param  list<int>  $versionIds
     * @return array<int, string> Version ID => version number
     */
    private function versionNumbers(StatsSubject $kind, array $versionIds): array
    {
        if ($versionIds === []) {
            return [];
        }

        $numbers = [];

        foreach ($kind->versionModel()::query()->withoutGlobalScopes()->whereKey($versionIds)->get(['id', 'version']) as $version) {
            $numbers[$version->id] = $version->version;
        }

        return $numbers;
    }
}
