<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\VirusTotalLink;
use App\Support\ModVersionBuildBackfill;
use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

final class ModVersionBuildService
{
    private const array PULLED_COLUMNS = [
        'link', 'content_length', 'etag', 'last_modified_header', 'spt_version_constraint', 'verification_status',
        'last_verified_at', 'downloads',
    ];

    /**
     * Mirror the oldest available build, or the oldest enabled one when none is available, onto the version's legacy
     * columns and VirusTotal rows, which old code still reads during a straddling deploy or after a swap-back. Removed in
     * the follow-up release.
     */
    public function syncLegacyColumns(ModVersion $version): void
    {
        $enabled = $version->builds()->where('disabled', false)->get();
        $available = $enabled->reject->isHeld();
        $builds = $available->isEmpty() ? $enabled : $available;
        $default = $builds->first();

        if ($default === null) {
            return;
        }

        $range = $builds->reject->isLegacy()->pluck('spt_version_constraint')->implode(' || ');

        $this->writeQuietly($version, [
            'link' => $default->link,
            'content_length' => $default->content_length,
            'etag' => $default->etag,
            'last_modified_header' => $default->last_modified_header,
            'verification_status' => $default->verification_status,
            'last_verified_at' => $default->last_verified_at,
            // The legacy column is a varchar(255); old code then sees only what the default build serves.
            'spt_version_constraint' => mb_strlen((string) $range) > 255 ? $default->spt_version_constraint : $range,
        ]);

        $links = $this->linkPairs($default->virusTotalLinks()->get());

        if ($links === $this->linkPairs($version->virusTotalLinks()->get())) {
            return;
        }

        $version->virusTotalLinks()->delete();
        $version->virusTotalLinks()->createMany(array_map(
            fn (array $pair): array => ['url' => $pair[0], 'label' => $pair[1]],
            $links,
        ));
    }

    /**
     * Hold the version while every enabled build is held, so PublishedScope hides it.
     */
    public function refreshHeldAt(ModVersion $version): void
    {
        $heldAts = $version->builds()->where('disabled', false)->pluck('held_at');

        $this->writeQuietly($version, ['held_at' => $heldAts->containsStrict(null) ? null : $heldAts->min()]);
    }

    /**
     * Set latest_build_at to the newest released build, else the version's own creation time.
     */
    public function refreshLatestBuildAt(ModVersion $version): void
    {
        // created_at is read from the row: callers such as version-action load the version with a partial select.
        $latest = $this->releasedBuilds()->where('mod_version_id', $version->id)->max('created_at')
            ?? DB::table('mod_versions')->where('id', $version->id)->value('created_at');

        $this->writeQuietly($version, ['latest_build_at' => $latest]);
    }

    public function refreshAllLatestBuildAt(): void
    {
        DB::table('mod_versions')->update([
            'latest_build_at' => $this->releasedBuilds()
                ->toBase()
                ->selectRaw('coalesce(max(mod_version_builds.created_at), mod_versions.created_at)')
                ->whereColumn('mod_version_builds.mod_version_id', 'mod_versions.id'),
        ]);
    }

    /**
     * Catch up with writes made by old code during a straddling deploy or after a rollback. Safe to re-run: a second
     * run finds nothing to do.
     *
     * @return array{created: int, pulled: int, attached: int}
     */
    public function reconcile(): array
    {
        $unattached = [];

        foreach (DB::table('verification_results')->whereNull('mod_version_build_id')->where('verifiable_type', ModVersion::class)->pluck('id') as $id) {
            if (is_numeric($id)) {
                $unattached[] = (int) $id;
            }
        }

        $created = ModVersionBuildBackfill::run();
        $pulled = $this->pullSingleBuildVersions();
        $attached = $this->attachVerificationResults($unattached);

        // Resolved here, not injected: SptVersionService already depends on this class.
        resolve(SptVersionService::class)->resolveAll();
        $this->refreshAllLatestBuildAt();

        return ['created' => $created, 'pulled' => $pulled, 'attached' => $attached];
    }

    /**
     * Copy the version's values onto its build where they differ. Only a sole enabled build is the version's mirror:
     * with several builds or a disabled one the dual write never touches the version, so it is not a source.
     */
    private function pullSingleBuildVersions(): int
    {
        $pulled = 0;

        ModVersion::query()
            ->withoutGlobalScopes()
            ->has('builds', '=', 1)
            ->whereHas('builds', fn (Builder $query): Builder => $query->where('disabled', false))
            ->with(['builds.virusTotalLinks', 'virusTotalLinks'])
            ->chunkById(200, function (Collection $versions) use (&$pulled): void {
                foreach ($versions as $version) {
                    /** @var ModVersionBuild $build */
                    $build = $version->builds->first();
                    $changed = false;

                    $values = array_combine(
                        self::PULLED_COLUMNS,
                        array_map($version->getAttribute(...), self::PULLED_COLUMNS),
                    );

                    foreach ($values as $column => $value) {
                        if ($this->comparable($column, $value) !== $this->comparable($column, $build->getAttribute($column))) {
                            $changed = true;
                        }
                    }

                    if ($changed) {
                        $build->forceFill($values)->saveQuietly(['touch' => false]);
                    }

                    $urls = fn (Collection $links): array => $links->pluck('url')->unique()->sort()->values()->all();

                    if ($urls($version->virusTotalLinks) !== $urls($build->virusTotalLinks)) {
                        $build->virusTotalLinks()->delete();
                        $build->virusTotalLinks()->createMany($version->virusTotalLinks
                            ->map(fn (VirusTotalLink $link): array => ['url' => $link->url, 'label' => $link->label])
                            ->all());
                        $changed = true;
                    }

                    if ($changed) {
                        $pulled++;
                    }
                }
            });

        return $pulled;
    }

    /**
     * Point results that still have no build at one: the backfill covers versions with an enabled build, so the rest go
     * to the oldest build of any status. Each build they end up on re-derives its status from its results.
     *
     * @param  list<int>  $resultIds  Ids of the build-less results seen before the backfill ran.
     */
    private function attachVerificationResults(array $resultIds): int
    {
        $attached = 0;
        $buildIds = [];

        foreach (array_chunk($resultIds, 500) as $chunk) {
            $rows = DB::table('verification_results')->whereIn('id', $chunk)->get(['id', 'verifiable_id', 'mod_version_build_id']);

            foreach ($rows as $row) {
                $buildId = $row->mod_version_build_id
                    ?? DB::table('mod_version_builds')->where('mod_version_id', $row->verifiable_id)->min('id');

                if (! is_numeric($buildId)) {
                    continue;
                }

                if ($row->mod_version_build_id === null) {
                    DB::table('verification_results')->where('id', $row->id)->update(['mod_version_build_id' => $buildId]);
                }

                $attached++;
                $buildIds[(int) $buildId] = true;
            }
        }

        // One model per query: the touch and the version's observer lazy-load relations, which strict mode forbids on
        // models hydrated in a batch.
        foreach (array_keys($buildIds) as $buildId) {
            $build = ModVersionBuild::query()->find($buildId);

            if ($build === null) {
                continue;
            }

            $build->refreshVerificationStatus();
            $this->syncLegacyColumns($build->modVersion);
        }

        return $attached;
    }

    private function comparable(string $column, mixed $value): mixed
    {
        return match (true) {
            in_array($column, ['content_length', 'downloads'], true) => is_numeric($value) ? (int) $value : null,
            $value instanceof CarbonInterface => $value->format('Y-m-d H:i:s'),
            $value instanceof BackedEnum => $value->value,
            default => $value,
        };
    }

    /**
     * Available builds that are legacy or cover a released SPT version, whoever is viewing.
     *
     * @return Builder<ModVersionBuild>
     */
    private function releasedBuilds(): Builder
    {
        return ModVersionBuild::query()
            ->available()
            ->where(fn (Builder $query): Builder => $query
                ->where('mod_version_builds.spt_version_constraint', '')
                ->orWhereHas('sptVersions', fn (Builder $sptQuery): Builder => $sptQuery
                    ->whereNotNull('spt_versions.publish_date')
                    ->where('spt_versions.publish_date', '<=', now())));
    }

    /**
     * @param  Collection<int, VirusTotalLink>  $links
     * @return list<array{0: string, 1: string|null}>
     */
    private function linkPairs(Collection $links): array
    {
        return array_values($links->map(fn (VirusTotalLink $link): array => [$link->url, $link->label])->sort()->all());
    }

    /**
     * Write straight to the row instead of updateQuietly. A nested save inside the version's own "saved" event would
     * compare against the not-yet-synced original, skip columns that just changed, and sync the original so the outer
     * save never touches the mod.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function writeQuietly(ModVersion $version, array $attributes): void
    {
        $version->forceFill($attributes);

        DB::table('mod_versions')
            ->where('id', $version->id)
            ->update(array_intersect_key($version->getAttributes(), $attributes));

        $version->syncOriginalAttributes(array_keys($attributes));
    }
}
