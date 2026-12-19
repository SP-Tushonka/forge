<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\Scopes\PublishedSptVersionScope;
use App\Models\SptVersion;
use App\Services\ModVersionBuildService;
use App\Services\SptVersionService;
use App\Support\HomepageSectionCache;
use App\Support\VersionMatcher;
use Carbon\CarbonInterface;
use Composer\Semver\Constraint\MultiConstraint;
use Composer\Semver\Interval;
use Composer\Semver\Intervals;
use Composer\Semver\VersionParser;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One-off for the SPT 5.0 release. Delete it in the release after it has run on prod.
 */
#[Description('Cut SPT ranges that accept 5.0.0 down to the one minor line their author meant')]
#[Signature('app:rewrite-open-spt-constraints {--dry-run : Print the rewrites without saving anything}')]
final class RewriteOpenSptConstraintsCommand extends Command
{
    public function handle(ModVersionBuildService $buildService, SptVersionService $sptVersionService): int
    {
        $lines = $this->lines();

        // An author who pinned the version to publish with 5.0.0 is claiming 5.0 support, so the range stays.
        $pinnedTo5 = DB::table('mod_version_spt_version')
            ->join('spt_versions', 'spt_versions.id', '=', 'mod_version_spt_version.spt_version_id')
            ->where('spt_versions.version', '5.0.0')
            ->where('mod_version_spt_version.pinned_to_spt_publish', true)
            ->pluck('mod_version_spt_version.mod_version_id')
            ->flip()
            ->all();

        /** @var array<int, array{ModVersionBuild, string}> $rewrites */
        $rewrites = [];

        /** @var array<int, array{ModVersionBuild, string}> $skipped */
        $skipped = [];

        ModVersionBuild::query()
            ->with(['modVersion' => fn (Relation $query): Relation => $query->withoutGlobalScopes()])
            ->chunkById(500, function (EloquentCollection $builds) use ($lines, $pinnedTo5, &$rewrites, &$skipped): void {
                /** @var ModVersionBuild $build */
                foreach ($builds as $build) {
                    $constraint = $build->spt_version_constraint;

                    if (! VersionMatcher::satisfies('5.0.0', $constraint)) {
                        continue;
                    }

                    if (VersionMatcher::withinOneMinorVersion($constraint)) {
                        continue;
                    }

                    if (isset($pinnedTo5[$build->mod_version_id])) {
                        $skipped[] = [$build, 'publishes with SPT 5.0.0'];

                        continue;
                    }

                    $line = $this->lineFor($constraint, $build->modVersion, $lines);

                    if ($line !== null) {
                        $rewrites[] = [$build, $this->cut($constraint, $line)];
                    } elseif (VersionMatcher::lowerBound($constraint) === null) {
                        $skipped[] = [$build, 'matches no line before 5'];
                    } else {
                        $skipped[] = [$build, 'published during a later line'];
                    }
                }
            });

        $dryRun = (bool) $this->option('dry-run');
        $versionIds = collect($rewrites)->map(fn (array $rewrite): int => $rewrite[0]->mod_version_id)->unique();

        $this->line($dryRun ? 'Would rewrite' : 'Rewrote');
        $this->table(['Now', 'Becomes', 'Versions', 'Mods'], $this->rewriteRows($rewrites));

        if ($skipped !== []) {
            $this->line('Skipped (left as they are)');
            $this->table(['Mod', 'Constraint', 'Reason', 'Versions', 'Published'], $this->skippedRows($skipped));
        }

        if ($dryRun) {
            $this->info('Dry run: nothing was saved.');

            return Command::SUCCESS;
        }

        if ($rewrites !== []) {
            $this->apply($rewrites, $versionIds, $buildService, $sptVersionService);
        }

        $this->info(sprintf('Rewrote %d builds on %d versions.', count($rewrites), $versionIds->count()));

        return Command::SUCCESS;
    }

    /**
     * The SPT lines before 5, keyed "X.Y" in ascending order. A line's release date is its lowest patch's publish date.
     *
     * @return array<string, array{versions: list<string>, released: ?CarbonInterface}>
     */
    private function lines(): array
    {
        $lines = [];

        SptVersion::query()
            ->withoutGlobalScope(PublishedSptVersionScope::class)
            ->where('version_major', '<', 5)
            ->orderBy('version_major')
            ->orderBy('version_minor')
            ->orderBy('version_patch')
            ->get(['version', 'version_major', 'version_minor', 'publish_date'])
            ->each(function (SptVersion $sptVersion) use (&$lines): void {
                $key = $sptVersion->version_major.'.'.$sptVersion->version_minor;
                $lines[$key] ??= ['versions' => [], 'released' => $sptVersion->publish_date];
                $lines[$key]['versions'][] = $sptVersion->version;
            });

        return $lines;
    }

    /**
     * The "X.Y" line a build keeps, or null when it is left alone: an author who published during a later line than
     * the one their range starts from gets no guess made for them.
     *
     * @param  array<string, array{versions: list<string>, released: ?CarbonInterface}>  $lines
     */
    private function lineFor(string $constraint, ModVersion $version, array $lines): ?string
    {
        $matched = array_keys(array_filter(
            $lines,
            fn (array $line): bool => VersionMatcher::satisfiedBy($line['versions'], $constraint) !== [],
        ));

        $lower = VersionMatcher::lowerBound($constraint);

        if ($lower === null) {
            return Arr::last($matched);
        }

        $line = Str::beforeLast($lower, '.');
        $publishedAt = ($version->published_at ?? $version->created_at)?->min(now());
        $era = Arr::last($matched, fn (string $key): bool => $publishedAt !== null
            && $lines[$key]['released']?->lte($publishedAt) === true);

        return $era === null || $era === $line ? $line : null;
    }

    /**
     * Intersect the constraint with the line, written in tilde form where the result runs to the line's end.
     */
    private function cut(string $constraint, string $line): string
    {
        [$major, $minor] = array_map(intval(...), explode('.', $line));
        $next = sprintf('%d.%d.0', $major, $minor + 1);
        $parser = new VersionParser;
        $cut = new MultiConstraint([
            $parser->parseConstraints($constraint),
            $parser->parseConstraints(sprintf('>=%d.%d.0 <%s', $major, $minor, $next)),
        ]);

        return collect(Intervals::get($cut)['numeric'])
            ->map(function (Interval $interval) use ($next): string {
                $start = $interval->getStart();
                $end = $interval->getEnd();
                $from = $this->plain($start->getVersion());
                $to = $this->plain($end->getVersion());

                return match (true) {
                    $start->getOperator() === '>=' && $end->getOperator() === '<=' && $from === $to => $from,
                    $start->getOperator() === '>=' && $end->getOperator() === '<' && $to === $next => '~'.$from,
                    default => sprintf('%s%s %s%s', $start->getOperator(), $from, $end->getOperator(), $to),
                };
            })
            ->implode(' || ');
    }

    /**
     * Reduce a normalized Composer version such as "4.1.3.0-dev" to "4.1.3".
     */
    private function plain(string $normalized): string
    {
        return implode('.', array_slice(explode('.', Str::before($normalized, '-')), 0, 3));
    }

    /**
     * Write the builds without model events or timestamps, then refresh everything derived from their ranges.
     *
     * @param  array<int, array{ModVersionBuild, string}>  $rewrites
     * @param  Collection<int, int>  $versionIds
     */
    private function apply(array $rewrites, Collection $versionIds, ModVersionBuildService $buildService, SptVersionService $sptVersionService): void
    {
        $versions = DB::transaction(function () use ($rewrites, $versionIds, $buildService): EloquentCollection {
            foreach ($rewrites as [$build, $constraint]) {
                DB::table('mod_version_builds')->where('id', $build->id)->update(['spt_version_constraint' => $constraint]);
            }

            $versions = ModVersion::query()->withoutGlobalScopes()->findMany($versionIds->all());
            $versions->each(fn (ModVersion $version) => $buildService->syncLegacyColumns($version));

            return $versions;
        });

        // resolve() per version rather than resolveAll(): the latter skips drafts and scheduled versions when run
        // without a logged-in user.
        $versions->each(fn (ModVersion $version) => $sptVersionService->resolve($version));

        SptVersion::query()->withoutGlobalScope(PublishedSptVersionScope::class)->get()->each->updateModCount();
        Mod::query()->whereIn('id', $versions->pluck('mod_id')->unique())->get()->each(fn (Mod $mod) => $mod->searchable());
        HomepageSectionCache::flushModSections();
    }

    /**
     * @param  array<int, array{ModVersionBuild, string}>  $rewrites
     * @return array<int, array<int, int|string>>
     */
    private function rewriteRows(array $rewrites): array
    {
        return collect($rewrites)
            ->groupBy(fn (array $rewrite): string => $rewrite[0]->spt_version_constraint."\0".$rewrite[1])
            ->map(fn (Collection $group): array => [
                $group->firstOrFail()[0]->spt_version_constraint,
                $group->firstOrFail()[1],
                $group->map(fn (array $rewrite): int => $rewrite[0]->mod_version_id)->unique()->count(),
                $group->map(fn (array $rewrite): int => $rewrite[0]->modVersion->mod_id)->unique()->count(),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array{ModVersionBuild, string}>  $skipped
     * @return array<int, array<int, int|string>>
     */
    private function skippedRows(array $skipped): array
    {
        return collect($skipped)
            ->groupBy(fn (array $skip): string => $skip[0]->modVersion->mod_id."\0".$skip[0]->spt_version_constraint."\0".$skip[1])
            ->map(function (Collection $group): array {
                $dates = $group->map(fn (array $skip): string => ($skip[0]->modVersion->published_at ?? $skip[0]->modVersion->created_at)?->toDateString() ?? '-');

                [$build, $reason] = $group->firstOrFail();
                $earliest = $dates->min() ?? '-';
                $latest = $dates->max() ?? '-';

                return [
                    $build->modVersion->mod_id,
                    $build->spt_version_constraint,
                    $reason,
                    $group->map(fn (array $skip): int => $skip[0]->mod_version_id)->unique()->count(),
                    $earliest === $latest ? $earliest : $earliest.' to '.$latest,
                ];
            })
            ->values()
            ->all();
    }
}
