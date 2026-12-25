<?php

declare(strict_types=1);

namespace App\Support\Stats;

use App\Enums\StatsSubject;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Which SPT line everything belonged to on a given UTC day: the newest line covered by then that was already released,
 * else the newest covered one, else Legacy. Loaded once per run, never kept in a singleton.
 */
final class SptLineMap
{
    /**
     * The publish dates of SPT 3 and older are the day they were imported, so those lines always count as released.
     */
    private const int LAST_IMPORTED_MAJOR = 3;

    /**
     * @var array<string, array<string, array<int, int>>> Group => day => ID => line
     */
    private array $memo = [];

    /**
     * @param  array<string, array<int, array<int, string>>>  $coverage  Group => ID => line => first day it was covered
     * @param  array<int, string|null>  $releaseDays  Line => day it was released, null when it is not
     */
    private function __construct(
        private readonly array $coverage,
        private readonly array $releaseDays,
    ) {}

    public static function load(): self
    {
        $coverage = [];
        $releaseDays = [];

        foreach (self::buildRows() as $row) {
            $build = (array) $row;
            $buildId = Arr::integer($build, 'id');
            $coverage['build'][$buildId] ??= [];

            if ($build['version_major'] === null) {
                continue;
            }

            $major = Arr::integer($build, 'version_major');
            $line = SptLine::encode($major, Arr::integer($build, 'version_minor'));
            $releaseDays[$line] = $major <= self::LAST_IMPORTED_MAJOR ? '' : self::day($build['released_at']);

            $since = self::day($build['created_at']) ?? '';
            $coverage['build'][$buildId][$line] = $since;

            foreach (['mod_version' => 'mod_version_id', StatsSubject::Mod->value => 'mod_id'] as $group => $column) {
                $id = Arr::integer($build, $column);
                $coverage[$group][$id][$line] = min($coverage[$group][$id][$line] ?? $since, $since);
            }
        }

        foreach (self::addonVersionRows() as $row) {
            $addonVersion = (array) $row;
            $addonVersionId = Arr::integer($addonVersion, 'id');
            $addonId = Arr::integer($addonVersion, 'addon_id');
            $createdOn = self::day($addonVersion['created_at']) ?? '';

            foreach ($coverage['mod_version'][Arr::integer($addonVersion, 'mod_version_id')] ?? [] as $line => $since) {
                $coverage['addon_version'][$addonVersionId][$line] = min($coverage['addon_version'][$addonVersionId][$line] ?? $since, $since);

                // The addon itself did not cover the line before this version of it existed.
                $since = max($since, $createdOn);
                $coverage[StatsSubject::Addon->value][$addonId][$line] = min($coverage[StatsSubject::Addon->value][$addonId][$line] ?? $since, $since);
            }
        }

        return new self($coverage, $releaseDays);
    }

    /**
     * Null when the build no longer exists. A build created after the day is Legacy.
     */
    public function build(int $buildId, CarbonImmutable $day): ?int
    {
        return isset($this->coverage['build'][$buildId]) ? $this->lineOn('build', $buildId, $day) : null;
    }

    /**
     * The line of a mod version or addon version.
     */
    public function version(StatsSubject $kind, int $versionId, CarbonImmutable $day): int
    {
        $group = match ($kind) {
            StatsSubject::Mod => 'mod_version',
            StatsSubject::Addon => 'addon_version',
        };

        return $this->lineOn($group, $versionId, $day);
    }

    /**
     * The newest line of a mod or addon across all its versions.
     */
    public function item(StatsSubject $kind, int $itemId, CarbonImmutable $day): int
    {
        return $this->lineOn($kind->value, $itemId, $day);
    }

    /**
     * Every day asked about stays memoized, so a run over years has to drop them as it goes.
     */
    public function forgetDays(): void
    {
        $this->memo = [];
    }

    /**
     * One row per build and line, or a single row without a line for a build that covers no SPT version.
     *
     * @return Collection<int, stdClass>
     */
    private static function buildRows(): Collection
    {
        $lines = DB::table('spt_versions')
            ->select(['id', 'version_major', 'version_minor'])
            ->selectRaw("FIRST_VALUE(publish_date) OVER (
                PARTITION BY version_major, version_minor
                ORDER BY version_patch, CASE WHEN version_labels = '' THEN 0 ELSE 1 END, version_labels
            ) as released_at");

        return DB::table('mod_version_builds')
            ->join('mod_versions', 'mod_versions.id', '=', 'mod_version_builds.mod_version_id')
            ->leftJoin('mod_version_build_spt_version', 'mod_version_build_spt_version.mod_version_build_id', '=', 'mod_version_builds.id')
            ->leftJoinSub($lines, 'spt_lines', 'spt_lines.id', '=', 'mod_version_build_spt_version.spt_version_id')
            ->distinct()
            ->get([
                'mod_version_builds.id',
                'mod_version_builds.mod_version_id',
                'mod_versions.mod_id',
                'mod_version_builds.created_at',
                'spt_lines.version_major',
                'spt_lines.version_minor',
                'spt_lines.released_at',
            ]);
    }

    /**
     * One row per addon version and mod version it works with.
     *
     * @return Collection<int, stdClass>
     */
    private static function addonVersionRows(): Collection
    {
        return DB::table('addon_versions')
            ->join('addon_resolved_mod_versions', 'addon_resolved_mod_versions.addon_version_id', '=', 'addon_versions.id')
            ->get([
                'addon_versions.id',
                'addon_versions.addon_id',
                'addon_versions.created_at',
                'addon_resolved_mod_versions.mod_version_id',
            ]);
    }

    /**
     * @param  mixed  $timestamp  UTC "Y-m-d H:i:s" string or null.
     */
    private static function day(mixed $timestamp): ?string
    {
        return is_string($timestamp) ? mb_substr($timestamp, 0, 10) : null;
    }

    private function lineOn(string $group, int $id, CarbonImmutable $day): int
    {
        $date = $day->utc()->toDateString();

        return $this->memo[$group][$date][$id] ??= $this->newestLine($this->coverage[$group][$id] ?? [], $date);
    }

    /**
     * @param  array<int, string>  $coverage  Line => first day it was covered
     */
    private function newestLine(array $coverage, string $date): int
    {
        $covered = array_keys(array_filter($coverage, fn (string $since): bool => $since <= $date));
        $released = array_filter($covered, fn (int $line): bool => $this->releaseDays[$line] !== null && $this->releaseDays[$line] <= $date);

        return max([SptLine::LEGACY, ...($released === [] ? $covered : $released)]);
    }
}
