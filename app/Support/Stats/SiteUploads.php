<?php

declare(strict_types=1);

namespace App\Support\Stats;

use App\Enums\StatsSubject;
use App\Support\DataTransferObjects\SiteStatsFilters;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * What counts as an upload, and the SPT line it counts under. Everything that was created counts, published or not, on
 * its UTC day. The from and to days are both included.
 */
final class SiteUploads
{
    /**
     * New mods or addons, under the line their first version had when it was created.
     *
     * @return list<array{item_id: int, created_at: CarbonImmutable, line: int}>
     */
    public function items(StatsSubject $kind, CarbonImmutable $from, CarbonImmutable $to, SptLineMap $lines): array
    {
        $items = new ($kind->model())()->getTable();

        $rows = $this->createdBetween(DB::table($items), $items.'.created_at', $from, $to)
            ->leftJoinSub($this->numberedVersions($kind), 'versions', fn (JoinClause $join): JoinClause => $join
                ->on('versions.item_id', '=', $items.'.id')
                ->where('versions.version_order', 1))
            ->get([$items.'.id as item_id', $items.'.created_at', 'versions.version_id', 'versions.created_at as version_created_at']);

        return array_values($rows->map(function (stdClass $row) use ($kind, $lines): array {
            $item = (array) $row;

            return [
                'item_id' => Arr::integer($item, 'item_id'),
                'created_at' => $this->createdAt($item),
                'line' => $item['version_id'] === null
                    ? SptLine::LEGACY
                    : $lines->version($kind, Arr::integer($item, 'version_id'), $this->createdAt($item, 'version_created_at')),
            ];
        })->all());
    }

    /**
     * Versions that are not the first of their mod or addon.
     *
     * @return list<array{item_id: int, version_id: int, created_at: CarbonImmutable, line: int}>
     */
    public function updates(StatsSubject $kind, CarbonImmutable $from, CarbonImmutable $to, SptLineMap $lines): array
    {
        $rows = $this->createdBetween(DB::query()->fromSub($this->numberedVersions($kind), 'versions'), 'versions.created_at', $from, $to)
            ->where('versions.version_order', '>', 1)
            ->get(['versions.item_id', 'versions.version_id', 'versions.created_at']);

        return array_values($rows->map(function (stdClass $row) use ($kind, $lines): array {
            $version = (array) $row;
            $versionId = Arr::integer($version, 'version_id');
            $createdAt = $this->createdAt($version);

            return [
                'item_id' => Arr::integer($version, 'item_id'),
                'version_id' => $versionId,
                'created_at' => $createdAt,
                'line' => $lines->version($kind, $versionId, $createdAt),
            ];
        })->all());
    }

    /**
     * New items and updates together, only those of the picked line.
     *
     * @return list<array{item_id: int, version_id?: int, created_at: CarbonImmutable, line: int}>
     */
    public function itemsAndUpdates(StatsSubject $kind, CarbonImmutable $from, CarbonImmutable $to, SptLineMap $lines, SiteStatsFilters $filters): array
    {
        return array_values(array_filter(
            [...$this->items($kind, $from, $to, $lines), ...$this->updates($kind, $from, $to, $lines)],
            fn (array $upload): bool => $filters->includesLine($upload['line']),
        ));
    }

    /**
     * Mod version builds or addon versions, with null bytes when the size is unknown.
     *
     * @return list<array{item_id: int, version_id: int, created_at: CarbonImmutable, line: int, bytes: int|null}>
     */
    public function files(StatsSubject $kind, CarbonImmutable $from, CarbonImmutable $to, SptLineMap $lines): array
    {
        $rows = match ($kind) {
            StatsSubject::Mod => $this->createdBetween(DB::table('mod_version_builds'), 'mod_version_builds.created_at', $from, $to)
                ->join('mod_versions', 'mod_versions.id', '=', 'mod_version_builds.mod_version_id')
                ->get([
                    'mod_versions.mod_id as item_id',
                    'mod_version_builds.mod_version_id as version_id',
                    'mod_version_builds.id as build_id',
                    'mod_version_builds.created_at',
                    'mod_version_builds.content_length',
                ]),
            StatsSubject::Addon => $this->createdBetween(DB::table('addon_versions'), 'created_at', $from, $to)
                ->get(['addon_id as item_id', 'id as version_id', 'created_at', 'content_length']),
        };

        return array_values($rows->map(function (stdClass $row) use ($kind, $lines): array {
            $file = (array) $row;
            $versionId = Arr::integer($file, 'version_id');
            $createdAt = $this->createdAt($file);
            $buildLine = $kind === StatsSubject::Mod ? $lines->build(Arr::integer($file, 'build_id'), $createdAt) : null;

            return [
                'item_id' => Arr::integer($file, 'item_id'),
                'version_id' => $versionId,
                'created_at' => $createdAt,
                'line' => $buildLine ?? $lines->version($kind, $versionId, $createdAt),
                'bytes' => is_int($file['content_length']) && $file['content_length'] > 0 ? $file['content_length'] : null,
            ];
        })->all());
    }

    private function createdBetween(Builder $query, string $column, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return $query
            ->where($column, '>=', $from->utc()->startOfDay())
            ->where($column, '<', $to->utc()->startOfDay()->addDay());
    }

    /**
     * Every version with its position among those of its mod or addon, oldest first. Imported versions have IDs that don't
     * follow their dates, so the lowest ID is not always the first version.
     */
    private function numberedVersions(StatsSubject $kind): Builder
    {
        return DB::table(new ($kind->versionModel())()->getTable())
            ->select([$kind->foreignKey().' as item_id', 'id as version_id', 'created_at'])
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY '.$kind->foreignKey().' ORDER BY created_at, id) as version_order')
            ->whereNotNull('created_at');
    }

    /**
     * @param  array<mixed>  $row
     */
    private function createdAt(array $row, string $column = 'created_at'): CarbonImmutable
    {
        return CarbonImmutable::parse(Arr::string($row, $column), 'UTC');
    }
}
