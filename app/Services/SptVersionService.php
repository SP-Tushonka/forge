<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ModVersion;
use App\Models\Scopes\PublishedSptVersionScope;
use App\Models\SptVersion;
use App\Support\VersionMatcher;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of the build and version SPT pivots. The version pivot is the union of its enabled builds' pivots.
 */
final readonly class SptVersionService
{
    public function __construct(private ModVersionBuildService $modVersionBuildService) {}

    /**
     * Resolve the SPT versions of every build of the given mod version, then link the version to their union.
     */
    public function resolve(ModVersion $modVersion): void
    {
        $builds = $modVersion->builds()->get();

        // Only versions created by old code during a swap-back lack builds; the reconciler gives them one.
        if ($builds->isEmpty()) {
            return;
        }

        $availableVersions = $this->getAvailableVersions();
        $union = [];

        foreach ($builds as $build) {
            $sptVersionIds = $this->satisfyConstraint($build->spt_version_constraint, $availableVersions);
            $build->sptVersions()->sync($sptVersionIds);

            if (! $build->disabled) {
                $union = [...$union, ...$sptVersionIds];
            }
        }

        $pinned = array_flip($modVersion->sptVersions()
            ->wherePivot('pinned_to_spt_publish', true)
            ->pluck('spt_versions.id')
            ->all());

        $pivotData = [];
        foreach (array_unique($union) as $sptVersionId) {
            $pivotData[$sptVersionId] = ['pinned_to_spt_publish' => isset($pinned[$sptVersionId])];
        }

        $modVersion->sptVersions()->sync($pivotData);
    }

    /**
     * Resolve the SPT versions for every mod version's builds using batched reads and writes, caching the satisfying
     * version IDs per distinct constraint and reconciling both pivot tables with diffed bulk inserts and deletes.
     */
    public function resolveAll(): void
    {
        $availableVersions = $this->getAvailableVersions();

        /** @var array<string, array<int>> $satisfyingIdsByConstraint */
        $satisfyingIdsByConstraint = [];

        ModVersion::query()
            ->select(['id'])
            ->with('builds:id,mod_version_id,spt_version_constraint,disabled')
            ->chunkById(500, function (EloquentCollection $modVersions) use ($availableVersions, &$satisfyingIdsByConstraint): void {
                $desiredByBuild = [];
                $desiredByVersion = [];

                /** @var ModVersion $modVersion */
                foreach ($modVersions as $modVersion) {
                    if ($modVersion->builds->isEmpty()) {
                        continue;
                    }

                    $union = [];

                    foreach ($modVersion->builds as $build) {
                        $constraint = $build->spt_version_constraint;
                        $satisfyingIdsByConstraint[$constraint] ??= $this->satisfyConstraint($constraint, $availableVersions);
                        $desiredByBuild[$build->id] = $satisfyingIdsByConstraint[$constraint];

                        if (! $build->disabled) {
                            $union = [...$union, ...$satisfyingIdsByConstraint[$constraint]];
                        }
                    }

                    $desiredByVersion[$modVersion->id] = array_values(array_unique($union));
                }

                $this->reconcilePivots('mod_version_build_spt_version', 'mod_version_build_id', $desiredByBuild);
                $this->reconcilePivots('mod_version_spt_version', 'mod_version_id', $desiredByVersion, ['pinned_to_spt_publish' => false]);
            });

        $this->modVersionBuildService->refreshAllLatestBuildAt();
    }

    /**
     * Reconcile a pivot table with the desired state: bulk-insert missing rows and delete stale rows, leaving matching
     * rows (and their pinned_to_spt_publish values) untouched.
     *
     * @param  array<int, array<int>>  $desired  Satisfying SPT version IDs keyed by parent ID.
     * @param  array<string, mixed>  $insertDefaults  Extra columns for inserted rows.
     */
    private function reconcilePivots(string $table, string $parentKey, array $desired, array $insertDefaults = []): void
    {
        if ($desired === []) {
            return;
        }

        $existingByParent = [];
        $existingRows = DB::table($table)
            ->whereIn($parentKey, array_keys($desired))
            ->get([$parentKey.' as parent_id', 'spt_version_id']);

        foreach ($existingRows as $row) {
            /** @var object{parent_id: int, spt_version_id: int} $row */
            $existingByParent[$row->parent_id][] = $row->spt_version_id;
        }

        $now = now();
        $inserts = [];
        $staleByParent = [];

        foreach ($desired as $parentId => $sptVersionIds) {
            $existing = $existingByParent[$parentId] ?? [];

            foreach (array_diff($sptVersionIds, $existing) as $sptVersionId) {
                $inserts[] = [
                    $parentKey => $parentId,
                    'spt_version_id' => $sptVersionId,
                    ...$insertDefaults,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            $stale = array_diff($existing, $sptVersionIds);
            if ($stale !== []) {
                $staleByParent[$parentId] = array_values($stale);
            }
        }

        foreach (array_chunk($inserts, 500) as $insertChunk) {
            DB::table($table)->insertOrIgnore($insertChunk);
        }

        if ($staleByParent !== []) {
            DB::table($table)
                ->where(function (Builder $query) use ($parentKey, $staleByParent): void {
                    foreach ($staleByParent as $parentId => $sptVersionIds) {
                        $query->orWhere(fn (Builder $subQuery): Builder => $subQuery
                            ->where($parentKey, $parentId)
                            ->whereIn('spt_version_id', $sptVersionIds));
                    }
                })
                ->delete();
        }
    }

    /**
     * Satisfies the given version constraint. Returns the IDs of the satisfying SptVersions.
     *
     * @param  Collection<string, int>  $availableVersions
     * @return array<int>
     */
    private function satisfyConstraint(string $constraint, Collection $availableVersions): array
    {
        return match ($constraint) {
            '' => [],
            default => $this->resolveSemverConstraint($constraint, $availableVersions),
        };
    }

    /**
     * Resolve a SemVer constraint to matching version IDs.
     *
     * When a constraint doesn't match any SPT versions, returns an empty array.
     * Mod versions with unresolvable constraints will show "Unknown SPT Version" on the front-end.
     *
     * @param  Collection<string, int>  $availableVersions
     * @return array<int, int>
     */
    private function resolveSemverConstraint(string $constraint, Collection $availableVersions): array
    {
        $satisfyingVersions = VersionMatcher::satisfiedBy($availableVersions->keys()->all(), $constraint);

        return collect($satisfyingVersions)
            ->map(fn (string $version): ?int => $availableVersions[$version] ?? null)
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Get all SPT versions, released or not, as a collection. Pivots must not depend on who triggered the resolve:
     * readers hide unreleased SPT versions through PublishedSptVersionScope, and a scheduled release fires no event
     * that would re-resolve a build saved before it.
     *
     * @return Collection<string, int>
     */
    private function getAvailableVersions(): Collection
    {
        /** @var Collection<string, int> */
        return SptVersion::query()
            ->withoutGlobalScope(PublishedSptVersionScope::class)
            ->orderBy('version', 'desc')
            ->pluck('id', 'version');
    }
}
