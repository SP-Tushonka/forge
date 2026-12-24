<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\CollaboratorPermission;
use App\Enums\ModIssueStatus;
use App\Enums\ModIssueType;
use App\Enums\PublishingBlockKind;
use App\Enums\StatsSource;
use App\Enums\StatsSubject;
use App\Models\Addon;
use App\Models\AddonDailyStat;
use App\Models\AddonVersionDailyDownload;
use App\Models\Mod;
use App\Models\ModDailyStat;
use App\Models\ModSptLineDailyDownload;
use App\Models\ModVersionBuild;
use App\Models\ModVersionDailyDownload;
use App\Models\User;
use App\Support\DataTransferObjects\StatsRange;
use App\Support\Stats\DownloadStatsCollector;
use App\Support\Stats\DownstreamModsQuery;
use App\Support\Stats\EngagementStatsQuery;
use App\Support\Stats\IssueStatsQuery;
use App\Support\Stats\StatsState;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Locale;

/**
 * Builds the stats payloads for mods and addons from the summary tables plus live engagement, shaped for flux:chart and plain
 * Blade. Payloads are cached against the stats version, which the sync increases whenever it writes, so a page refreshes
 * within one sync cycle without running its queries twice in between.
 *
 * @phpstan-type Change array{value: int|float, absolute: bool}
 * @phpstan-type SummaryTile array{key: string, label: string, total: int, change: Change|null}
 * @phpstan-type TrafficPoint array{date: string, label: string, downloads: int|null, views: int|null, partial: bool, release: string|null}
 * @phpstan-type EngagementPoint array{date: string, label: string, reactions: int, comments: int, endorsements: int, list_saves: int}
 * @phpstan-type Versions array{labels: array<string, string>, rows: list<array<string, int|string>>}
 * @phpstan-type SptLines array{labels: array<string, string>, rows: list<array<string, int|string>>}
 * @phpstan-type Country array{code: string, label: string, downloads: int, share: float}
 * @phpstan-type Downstream array{count: int, top: list<array{name: string, url: string, downloads: int}>}
 * @phpstan-type Since array{downloads: string|null, views: string|null}
 * @phpstan-type IssuePoint array{date: string, label: string, opened: int, closed: int}
 * @phpstan-type IssueBreakdown array{label: string, count: int, share: float}
 * @phpstan-type Issues array{open_now: int, opened: SummaryTile, closed: SummaryTile, median_close: string|null, series: list<IssuePoint>, by_type: list<IssueBreakdown>, by_status: list<IssueBreakdown>}
 * @phpstan-type ModReport array{summary: list<SummaryTile>, traffic: list<TrafficPoint>, versions: Versions, spt_lines: SptLines, countries: list<Country>, engagement: list<EngagementPoint>, downstream: Downstream, issues: Issues|null, since: Since}
 * @phpstan-type AddonReport array{summary: list<SummaryTile>, traffic: list<TrafficPoint>, versions: Versions, countries: list<Country>, engagement: list<EngagementPoint>, since: Since}
 * @phpstan-type OverviewRow array{name: string, url: string, badges: list<string>, parent: array{name: string, url: string}|null, downloads: int, downloads_change: Change|null, views: int, views_change: Change|null, trend: list<array{date: string, downloads: int|null}>}
 * @phpstan-type OverviewReport array{summary: list<SummaryTile>, traffic: list<TrafficPoint>, items: list<OverviewRow>, since: Since}
 */
final readonly class StatsService
{
    public const int COUNTRY_MIN_DOWNLOADS = 10;

    private const int CACHE_TTL_SECONDS = 3600;

    private const int TOP_VERSIONS = 5;

    private const int TOP_COUNTRIES = 10;

    private const int TOP_DOWNSTREAM = 10;

    /**
     * Below this previous-period count a percentage is noise ("+300%"), so the change is shown as a plain difference.
     */
    private const int ABSOLUTE_CHANGE_BELOW = 10;

    /**
     * @var array<string, string>
     */
    private const array ENGAGEMENT_LABELS = [
        'reactions' => 'Reactions',
        'comments' => 'Comments',
        'endorsements' => 'Endorsements',
        'list_saves' => 'List saves',
    ];

    public function __construct(
        private StatsState $state,
        private EngagementStatsQuery $engagement,
        private DownstreamModsQuery $downstream,
        private IssueStatsQuery $issues,
    ) {}

    /**
     * @return ModReport
     */
    public function forMod(Mod $mod, StatsRange $range): array
    {
        /** @var ModReport */
        return Cache::remember(
            $this->cacheKey('mod', $mod->id, $range),
            self::CACHE_TTL_SECONDS,
            fn (): array => $this->buildModReport($mod, $range),
        );
    }

    /**
     * @return AddonReport
     */
    public function forAddon(Addon $addon, StatsRange $range): array
    {
        /** @var AddonReport */
        return Cache::remember(
            $this->cacheKey('addon', $addon->id, $range),
            self::CACHE_TTL_SECONDS,
            fn (): array => $this->buildAddonReport($addon, $range),
        );
    }

    /**
     * Every mod, or every addon, whose stats the user may see. The key includes the IDs, so gaining or losing access
     * shows at once instead of on the next sync.
     *
     * @return OverviewReport
     */
    public function overview(StatsSubject $subject, User $user, StatsRange $range): array
    {
        $ids = $this->accessibleIds($subject, $user);

        /** @var OverviewReport */
        return Cache::remember(
            $this->cacheKey('overview-'.$subject->value, $user->id, $range).':'.hash('xxh128', implode(',', $ids)),
            self::CACHE_TTL_SECONDS,
            fn (): array => $this->buildOverview($subject, $user, $ids, $range),
        );
    }

    /**
     * The mods or addons the user owns or holds View stats on. Never cached.
     *
     * @return list<int>
     */
    public function accessibleIds(StatsSubject $subject, User $user): array
    {
        if ($user->isBlockedFromPublishing(PublishingBlockKind::from($subject->value))) {
            return [];
        }

        $ids = $subject->model()::query()
            ->withoutGlobalScopes()
            ->where(function (Builder $query) use ($user): void {
                $query
                    ->where('owner_id', $user->id)
                    ->orWhereHas('memberships', fn (Builder $memberships): Builder => $memberships
                        ->where('user_id', $user->id)
                        ->whereHas('grants', fn (Builder $grants): Builder => $grants->where('permission', CollaboratorPermission::ViewStats->value)));
            })
            ->orderBy('id')
            ->get(['id'])
            ->map(fn (Mod|Addon $model): int => $model->id)
            ->all();

        return array_values($ids);
    }

    private function cacheKey(string $subject, int $id, StatsRange $range): string
    {
        return sprintf('mod-stats:%d:%s:%d:%s', $this->state->version(), $subject, $id, $range->cacheKey());
    }

    /**
     * @return ModReport
     */
    private function buildModReport(Mod $mod, StatsRange $range): array
    {
        $releases = $this->withLateBuilds($mod, $range, $this->releases(StatsSubject::Mod, $mod->id, $range));

        return [
            ...$this->sharedReport(StatsSubject::Mod, $mod->id, $range, $releases),
            'spt_lines' => $this->sptLines($mod, $range),
            'downstream' => $this->downstreamFor($mod, $range),
            'issues' => $this->issues($mod, $range),
        ];
    }

    /**
     * @return AddonReport
     */
    private function buildAddonReport(Addon $addon, StatsRange $range): array
    {
        return $this->sharedReport(StatsSubject::Addon, $addon->id, $range, $this->releases(StatsSubject::Addon, $addon->id, $range));
    }

    /**
     * The parts mods and addons have in common.
     *
     * @param  array<string, string>  $releases
     * @return AddonReport
     */
    private function sharedReport(StatsSubject $subject, int $id, StatsRange $range, array $releases): array
    {
        $since = $this->since($subject);
        [$previousFrom] = $range->previousWindow();
        $daily = $this->dailyTotals($subject, [$id], $previousFrom, $range->end())[$id] ?? [];
        $engagement = $this->engagement->dailyCounts($subject, [$id], $previousFrom, $range->end());

        return [
            'summary' => $this->summary($range, $daily, $engagement, $since),
            'traffic' => $this->traffic($range, $daily, $since, $releases),
            'versions' => $this->versions($subject, $id, $range),
            'countries' => $this->countries($subject, $id, $range),
            'engagement' => $this->engagementSeries($range, $engagement),
            'since' => $this->sinceStrings($since),
        ];
    }

    /**
     * @param  list<int>  $ids
     * @return OverviewReport
     */
    private function buildOverview(StatsSubject $subject, User $user, array $ids, StatsRange $range): array
    {
        $columns = ['id', 'name', 'slug', 'disabled', 'published_at', ...($subject === StatsSubject::Addon ? ['mod_id', 'detached_at'] : [])];
        $models = $subject->model()::query()->withoutGlobalScopes()->whereKey($ids)->orderBy('name')->get($columns);
        $parents = $this->visibleParents($models->map($this->parentId(...))->all(), $user);

        $since = $this->since($subject);
        [$previousFrom] = $range->previousWindow();
        $perModel = $this->dailyTotals($subject, $ids, $previousFrom, $range->end());

        $combined = [];

        foreach ($perModel as $days) {
            foreach ($days as $date => $counts) {
                $combined[$date] ??= ['downloads' => 0, 'views' => 0];
                $combined[$date]['downloads'] += $counts['downloads'];
                $combined[$date]['views'] += $counts['views'];
            }
        }

        $rows = [];

        foreach ($models as $model) {
            $daily = $perModel[$model->id] ?? [];
            $downloads = $this->tile('downloads', 'Downloads', $this->column($daily, 'downloads'), $range, $this->comparable($since['downloads'], $range));
            $views = $this->tile('views', 'Views', $this->column($daily, 'views'), $range, $this->comparable($since['views'], $range));

            $rows[] = [
                'name' => $model->name,
                'url' => $subject->statsUrl($model->id, $model->slug),
                'badges' => $this->badges($model),
                'parent' => $parents[$this->parentId($model) ?? 0] ?? null,
                'downloads' => $downloads['total'],
                'downloads_change' => $downloads['change'],
                'views' => $views['total'],
                'views_change' => $views['change'],
                'trend' => array_map(
                    fn (array $point): array => ['date' => $point['date'], 'downloads' => $point['downloads']],
                    $this->traffic($range, $daily, $since),
                ),
            ];
        }

        return [
            'summary' => $this->summary($range, $combined, $this->engagement->dailyCounts($subject, $ids, $previousFrom, $range->end()), $since),
            'traffic' => $this->traffic($range, $combined, $since),
            'items' => $rows,
            'since' => $this->sinceStrings($since),
        ];
    }

    private function parentId(Mod|Addon $model): ?int
    {
        return $model instanceof Addon ? $model->mod_id : null;
    }

    /**
     * The parent mods the user may open. A parent usually belongs to someone else, so a hidden one must not be named.
     *
     * @param  array<int, int|null>  $modIds
     * @return array<int, array{name: string, url: string}>
     */
    private function visibleParents(array $modIds, User $user): array
    {
        $modIds = array_values(array_unique(array_filter($modIds)));

        if ($modIds === []) {
            return [];
        }

        $gate = Gate::forUser($user);
        $parents = [];

        foreach (Mod::query()->withoutGlobalScopes()->withVisibilityFlags()->with('collaborators')->whereKey($modIds)->get() as $mod) {
            if ($gate->allows('view', $mod)) {
                $parents[$mod->id] = ['name' => $mod->name, 'url' => $mod->detail_url];
            }
        }

        return $parents;
    }

    /**
     * @return array{downloads: CarbonImmutable|null, views: CarbonImmutable|null}
     */
    private function since(StatsSubject $subject): array
    {
        return [
            'downloads' => $this->state->dataSince($subject, StatsSource::Downloads),
            'views' => $this->state->dataSince($subject, StatsSource::Views),
        ];
    }

    /**
     * @param  array{downloads: CarbonImmutable|null, views: CarbonImmutable|null}  $since
     * @return Since
     */
    private function sinceStrings(array $since): array
    {
        return [
            'downloads' => $since['downloads']?->toDateString(),
            'views' => $since['views']?->toDateString(),
        ];
    }

    /**
     * A change figure is only fair when the source already had data at the start of the previous window.
     */
    private function comparable(?CarbonImmutable $since, StatsRange $range): bool
    {
        return $since instanceof CarbonImmutable && $since->lte($range->previousWindow()[0]);
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array<string, array{downloads: int, views: int}>> Mod or addon ID => Y-m-d => counts.
     */
    private function dailyTotals(StatsSubject $subject, array $ids, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($ids === []) {
            return [];
        }

        $ownerKey = $subject->foreignKey();
        $totals = [];
        $rows = $subject->dailyModel()::query()
            ->whereIn($ownerKey, $ids)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->get([$ownerKey, 'date', 'downloads', 'views']);

        foreach ($rows as $row) {
            $totals[$this->ownerId($row)][mb_substr((string) $row->date, 0, 10)] = ['downloads' => $row->downloads, 'views' => $row->views];
        }

        return $totals;
    }

    private function ownerId(ModDailyStat|AddonDailyStat $row): int
    {
        return $row instanceof ModDailyStat ? $row->mod_id : $row->addon_id;
    }

    /**
     * @param  array<string, array{downloads: int, views: int}>  $daily
     * @param  'downloads'|'views'  $field
     * @return array<string, int>
     */
    private function column(array $daily, string $field): array
    {
        return array_map(fn (array $counts): int => $counts[$field], $daily);
    }

    /**
     * @param  array<string, array{downloads: int, views: int}>  $daily
     * @param  array<string, array<string, int>>  $engagement
     * @param  array{downloads: CarbonImmutable|null, views: CarbonImmutable|null}  $since
     * @return list<SummaryTile>
     */
    private function summary(StatsRange $range, array $daily, array $engagement, array $since): array
    {
        $tiles = [
            $this->tile('downloads', 'Downloads', $this->column($daily, 'downloads'), $range, $this->comparable($since['downloads'], $range)),
            $this->tile('views', 'Views', $this->column($daily, 'views'), $range, $this->comparable($since['views'], $range)),
        ];

        foreach (self::ENGAGEMENT_LABELS as $metric => $label) {
            $tiles[] = $this->tile($metric, $label, $engagement[$metric] ?? [], $range, true);
        }

        return $tiles;
    }

    /**
     * @param  array<string, int>  $perDay
     * @return SummaryTile
     */
    private function tile(string $key, string $label, array $perDay, StatsRange $range, bool $comparable): array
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
     * @param  array<string, int>  $perDay
     */
    private function sumBetween(array $perDay, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $sum = 0;

        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            $sum += $perDay[$day->toDateString()] ?? 0;
        }

        return $sum;
    }

    /**
     * @return Change
     */
    private function change(int $current, int $previous): array
    {
        if ($previous < self::ABSOLUTE_CHANGE_BELOW) {
            return ['value' => $current - $previous, 'absolute' => true];
        }

        return ['value' => round(($current - $previous) / $previous * 100, 1), 'absolute' => false];
    }

    /**
     * @param  array<string, array{downloads: int, views: int}>  $daily
     * @param  array{downloads: CarbonImmutable|null, views: CarbonImmutable|null}  $since
     * @param  array<string, string>  $releases  Bucket key => versions released in it.
     * @return list<TrafficPoint>
     */
    private function traffic(StatsRange $range, array $daily, array $since, array $releases = []): array
    {
        $downloads = $this->column($daily, 'downloads');
        $views = $this->column($daily, 'views');
        $points = [];

        foreach ($range->buckets() as $bucket) {
            $points[] = [
                'date' => $bucket['key'],
                'label' => $bucket['label'],
                'downloads' => $this->hasData($bucket['end'], $since['downloads']) ? $this->sumBetween($downloads, $bucket['start'], $bucket['end']) : null,
                'views' => $this->hasData($bucket['end'], $since['views']) ? $this->sumBetween($views, $bucket['start'], $bucket['end']) : null,
                'partial' => $bucket['partial'],
                'release' => $releases[$bucket['key']] ?? null,
            ];
        }

        return $points;
    }

    private function hasData(CarbonImmutable $bucketEnd, ?CarbonImmutable $since): bool
    {
        return $since instanceof CarbonImmutable && $bucketEnd->gte($since);
    }

    /**
     * @return array<string, string> Bucket key => versions released in it.
     */
    private function releases(StatsSubject $subject, int $id, StatsRange $range): array
    {
        $releases = [];
        $versions = $subject->versionModel()::query()
            ->withoutGlobalScopes()
            ->where($subject->foreignKey(), $id)
            ->where('disabled', false)
            ->whereNull('held_at')
            ->whereBetween('published_at', [$range->start(), $range->end()->endOfDay()])
            ->where('published_at', '<=', now())
            ->oldest('published_at')
            ->get(['version', 'published_at']);

        foreach ($versions as $version) {
            if ($version->published_at === null) {
                continue;
            }

            $key = $range->bucketKey($version->published_at);
            $releases[$key] = isset($releases[$key]) ? $releases[$key].', '.$version->version : $version->version;
        }

        return $releases;
    }

    /**
     * @param  array<string, string>  $releases
     * @return array<string, string>
     */
    private function withLateBuilds(Mod $mod, StatsRange $range, array $releases): array
    {
        // A version's first build is its own upload, never a late one.
        $lateBuilds = ModVersionBuild::query()
            ->available()
            ->whereBetween('created_at', [$range->start(), $range->end()->endOfDay()])
            ->whereNotIn('id', ModVersionBuild::query()->selectRaw('MIN(id)')->groupBy('mod_version_id'))
            ->whereHas('modVersion', fn (Builder $query): Builder => $query
                ->withoutGlobalScopes()
                ->where('mod_id', $mod->id)
                ->where('disabled', false)
                ->whereNull('held_at')
                ->whereColumn('mod_version_builds.created_at', '>', 'mod_versions.published_at'))
            ->with(['modVersion', 'latestSptVersion'])
            ->orderBy('created_at')
            ->get();

        foreach ($lateBuilds as $build) {
            $key = $range->bucketKey($build->created_at ?? CarbonImmutable::now('UTC'));
            $name = $build->modVersion->version.' ('.$build->label().')';
            $releases[$key] = isset($releases[$key]) ? $releases[$key].', '.$name : $name;
        }

        return $releases;
    }

    /**
     * Downloads per SPT major line, newest line first and Legacy last. Lines come from the stored daily rows, so a line
     * keeps its history after the build that earned it is removed.
     *
     * @return SptLines
     */
    private function sptLines(Mod $mod, StatsRange $range): array
    {
        $rows = ModSptLineDailyDownload::query()
            ->where('mod_id', $mod->id)
            ->whereBetween('date', [$range->start()->toDateString(), $range->end()->toDateString()])
            ->where('downloads', '>', 0)
            ->get(['date', 'spt_line', 'downloads']);

        $lines = array_values(array_unique($rows->map(fn (ModSptLineDailyDownload $row): int => $row->spt_line)->all()));
        rsort($lines); // Legacy is 0, so it sorts last.

        $labels = [];

        foreach ($lines as $line) {
            $labels[$this->sptLineField($line)] = $line === 0 ? 'Legacy' : 'SPT '.$line.'.x';
        }

        $perBucket = [];

        foreach ($rows as $row) {
            $key = $range->bucketKey(CarbonImmutable::parse($row->date, 'UTC'));
            $field = $this->sptLineField($row->spt_line);
            $perBucket[$key][$field] = ($perBucket[$key][$field] ?? 0) + $row->downloads;
        }

        $chartRows = [];

        foreach ($range->buckets() as $bucket) {
            $point = ['date' => $bucket['key'], 'label' => $bucket['label']];

            foreach (array_keys($labels) as $field) {
                $point[$field] = $perBucket[$bucket['key']][$field] ?? 0;
            }

            $chartRows[] = $point;
        }

        return ['labels' => $labels, 'rows' => $chartRows];
    }

    private function sptLineField(int $line): string
    {
        return $line === 0 ? 'legacy' : 'spt'.$line;
    }

    /**
     * The newest versions with downloads in the range, by semver, each with its own series; everything older is folded
     * into one. Picking by recency (not download rank) keeps a version's colour stable when the range changes.
     *
     * @return Versions
     */
    private function versions(StatsSubject $subject, int $id, StatsRange $range): array
    {
        $versionKey = $subject->versionForeignKey();
        $labelColumn = $subject->versionLabelColumn();
        $rows = $subject->versionDailyModel()::query()
            ->where($subject->foreignKey(), $id)
            ->whereBetween('date', [$range->start()->toDateString(), $range->end()->toDateString()])
            ->get([$versionKey, 'date', 'downloads']);

        $versionIds = array_values(array_unique($rows->map($this->versionId(...))->all()));

        $newest = $subject->versionModel()::query()
            ->withoutGlobalScopes()
            ->whereKey($versionIds)
            ->orderByDesc('version_major')
            ->orderByDesc('version_minor')
            ->orderByDesc('version_patch')
            ->orderByRaw('CASE WHEN '.$labelColumn.' = ? THEN 0 ELSE 1 END', [''])
            ->orderBy($labelColumn)
            ->limit(self::TOP_VERSIONS)
            ->get(['id', 'version']);

        $fields = [];
        $labels = [];

        foreach ($newest->values() as $position => $version) {
            $field = 'v'.($position + 1);
            $fields[$version->id] = $field;
            $labels[$field] = $version->version;
        }

        if (count($versionIds) > count($fields)) {
            $labels['older'] = 'Older versions';
        }

        $perBucket = [];

        foreach ($rows as $row) {
            $key = $range->bucketKey(CarbonImmutable::parse($row->date, 'UTC'));
            $field = $fields[$this->versionId($row)] ?? 'older';
            $perBucket[$key][$field] = ($perBucket[$key][$field] ?? 0) + $row->downloads;
        }

        $chartRows = [];

        foreach ($range->buckets() as $bucket) {
            $point = ['date' => $bucket['key'], 'label' => $bucket['label']];

            foreach (array_keys($labels) as $field) {
                $point[$field] = $perBucket[$bucket['key']][$field] ?? 0;
            }

            $chartRows[] = $point;
        }

        return ['labels' => $labels, 'rows' => $chartRows];
    }

    private function versionId(ModVersionDailyDownload|AddonVersionDailyDownload $row): int
    {
        return $row instanceof ModVersionDailyDownload ? $row->mod_version_id : $row->addon_version_id;
    }

    /**
     * Range totals per country. Countries under the threshold are only ever counted inside "Other", never named, so a
     * small mod's or addon's page can't point at a single person.
     *
     * @return list<Country>
     */
    private function countries(StatsSubject $subject, int $id, StatsRange $range): array
    {
        $totals = [];
        $rows = $subject->countryDailyModel()::query()
            ->where($subject->foreignKey(), $id)
            ->whereBetween('date', [$range->start()->toDateString(), $range->end()->toDateString()])
            ->get(['country_code', 'downloads']);

        foreach ($rows as $row) {
            $totals[$row->country_code] = ($totals[$row->country_code] ?? 0) + $row->downloads;
        }

        $grand = array_sum($totals);

        if ($grand === 0) {
            return [];
        }

        $unknown = $totals[DownloadStatsCollector::UNKNOWN_COUNTRY] ?? 0;
        unset($totals[DownloadStatsCollector::UNKNOWN_COUNTRY]);
        arsort($totals);

        $countries = [];
        $otherDownloads = 0;
        $otherCountries = 0;

        foreach ($totals as $code => $downloads) {
            if (count($countries) < self::TOP_COUNTRIES && $downloads >= self::COUNTRY_MIN_DOWNLOADS) {
                $countries[] = $this->country((string) $code, $this->countryName((string) $code), $downloads, $grand);

                continue;
            }

            $otherDownloads += $downloads;
            $otherCountries++;
        }

        if ($otherCountries > 0) {
            $label = sprintf('Other (%d %s)', $otherCountries, Str::plural('country', $otherCountries));
            $countries[] = $this->country('other', $label, $otherDownloads, $grand);
        }

        if ($unknown > 0) {
            $countries[] = $this->country('unknown', 'Unknown', $unknown, $grand);
        }

        return $countries;
    }

    /**
     * @return Country
     */
    private function country(string $code, string $label, int $downloads, int $grand): array
    {
        return ['code' => $code, 'label' => $label, 'downloads' => $downloads, 'share' => round($downloads / $grand * 100, 1)];
    }

    private function countryName(string $code): string
    {
        $name = Locale::getDisplayRegion('-'.$code, 'en');

        return is_string($name) && $name !== '' ? $name : $code;
    }

    /**
     * @param  array<string, array<string, int>>  $engagement
     * @return list<EngagementPoint>
     */
    private function engagementSeries(StatsRange $range, array $engagement): array
    {
        $points = [];

        foreach ($range->buckets() as $bucket) {
            $points[] = [
                'date' => $bucket['key'],
                'label' => $bucket['label'],
                'reactions' => $this->sumBetween($engagement['reactions'] ?? [], $bucket['start'], $bucket['end']),
                'comments' => $this->sumBetween($engagement['comments'] ?? [], $bucket['start'], $bucket['end']),
                'endorsements' => $this->sumBetween($engagement['endorsements'] ?? [], $bucket['start'], $bucket['end']),
                'list_saves' => $this->sumBetween($engagement['list_saves'] ?? [], $bucket['start'], $bucket['end']),
            ];
        }

        return $points;
    }

    /**
     * The issue tracker panel, or null when the mod has the tracker switched off and the section should not render.
     *
     * @return Issues|null
     */
    private function issues(Mod $mod, StatsRange $range): ?array
    {
        if (! $mod->issues_enabled) {
            return null;
        }

        [$previousFrom] = $range->previousWindow();
        $counts = $this->issues->forMod($mod, $previousFrom, $range->end());

        $series = [];

        foreach ($range->buckets() as $bucket) {
            $series[] = [
                'date' => $bucket['key'],
                'label' => $bucket['label'],
                'opened' => $this->sumBetween($counts['opened'], $bucket['start'], $bucket['end']),
                'closed' => $this->sumBetween($counts['closed'], $bucket['start'], $bucket['end']),
            ];
        }

        return [
            'open_now' => $counts['open_now'],
            'opened' => $this->tile('issues_opened', 'Opened', $counts['opened'], $range, true),
            'closed' => $this->tile('issues_closed', 'Closed', $counts['closed'], $range, true),
            'median_close' => $this->medianCloseTime($counts['close_seconds']),
            'series' => $series,
            'by_type' => $this->issueBreakdown($counts['open_by_type'], fn (string $value): string => (ModIssueType::from($value))->label()),
            'by_status' => $this->issueBreakdown(
                $counts['open_by_status'],
                // Only open statuses appear here, and their labels read the same for every issue type.
                fn (string $value): string => (ModIssueStatus::from($value))->label(ModIssueType::Bug),
            ),
        ];
    }

    /**
     * The middle time-to-close of the issues closed in the range, as "2d 4h", or null when none were closed.
     *
     * @param  list<int>  $seconds
     */
    private function medianCloseTime(array $seconds): ?string
    {
        if ($seconds === []) {
            return null;
        }

        sort($seconds);
        $middle = intdiv(count($seconds), 2);
        $median = count($seconds) % 2 === 1
            ? $seconds[$middle]
            : intdiv($seconds[$middle - 1] + $seconds[$middle], 2);

        return CarbonInterval::seconds(max($median, 1))->cascade()->forHumans(['short' => true, 'parts' => 2]);
    }

    /**
     * @param  array<string, int>  $counts  Keyed by enum value.
     * @param  callable(string): string  $label
     * @return list<IssueBreakdown>
     */
    private function issueBreakdown(array $counts, callable $label): array
    {
        $total = array_sum($counts);

        if ($total === 0) {
            return [];
        }

        arsort($counts);
        $rows = [];

        foreach ($counts as $value => $count) {
            $rows[] = [
                'label' => $label((string) $value),
                'count' => $count,
                'share' => round($count / $total * 100, 1),
            ];
        }

        return $rows;
    }

    /**
     * @return Downstream
     */
    private function downstreamFor(Mod $mod, StatsRange $range): array
    {
        $ids = $this->downstream->dependentModIds($mod);

        if ($ids === []) {
            return ['count' => 0, 'top' => []];
        }

        $downloads = [];

        foreach ($this->dailyTotals(StatsSubject::Mod, $ids, $range->start(), $range->end()) as $modId => $days) {
            $downloads[$modId] = array_sum(array_column($days, 'downloads'));
        }

        $top = Mod::query()
            ->withoutGlobalScopes()
            ->whereKey($ids)
            ->get(['id', 'name', 'slug'])
            ->map(fn (Mod $dependent): array => [
                'name' => $dependent->name,
                'url' => route('mod.show', ['modId' => $dependent->id, 'slug' => $dependent->slug]),
                'downloads' => $downloads[$dependent->id] ?? 0,
            ])
            ->sortByDesc('downloads')
            ->take(self::TOP_DOWNSTREAM)
            ->values()
            ->all();

        return ['count' => count($ids), 'top' => array_values($top)];
    }

    /**
     * @return list<string>
     */
    private function badges(Mod|Addon $model): array
    {
        $badges = [];

        if ($model->disabled) {
            $badges[] = 'Disabled';
        } elseif ($model->published_at === null || $model->published_at->isFuture()) {
            $badges[] = 'Unpublished';
        }

        if ($model instanceof Addon && $model->isDetached()) {
            $badges[] = 'Detached';
        }

        return $badges;
    }
}
