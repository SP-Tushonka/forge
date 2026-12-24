<?php

declare(strict_types=1);

namespace App\Observers;

use App\Contracts\DependencyResolver;
use App\Enums\VerificationTrigger;
use App\Models\AddonVersion;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\Scopes\PublishedScope;
use App\Models\VirusTotalLink;
use App\Services\AddonVersionService;
use App\Services\ModVersionBuildService;
use App\Services\SptVersionService;
use App\Services\Verification\BuildHoldService;
use App\Support\HomepageSectionCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

final readonly class ModVersionObserver
{
    /**
     * Legacy columns that still act as a single-build facade: code that writes them on the version, such as seeders and
     * the factory, keeps working until the follow-up release drops them.
     */
    private const array FACADE_COLUMNS = ['link', 'content_length', 'etag', 'last_modified_header', 'spt_version_constraint'];

    private const array FIRST_BUILD_COLUMNS = [
        ...self::FACADE_COLUMNS,
        'verification_status', 'last_verified_at', 'downloads', 'subscribers_notified_at', 'discord_notification_sent',
        'created_at', 'updated_at',
    ];

    /**
     * Saves a build without touching the version, whose own "saved" event follows and resolves the builds anyway.
     */
    private const array NO_TOUCH = ['touch' => false];

    public function __construct(
        private DependencyResolver $dependencyVersionService,
        private SptVersionService $sptVersionService,
        private AddonVersionService $addonVersionService,
        private ModVersionBuildService $modVersionBuildService,
        private BuildHoldService $buildHoldService,
    ) {}

    /**
     * Handle the ModVersion "created" event.
     */
    public function created(ModVersion $modVersion): void
    {
        // Only keys set on the model: columns left out fall back to their database defaults, as on the version.
        $modVersion->builds()
            ->make(array_intersect_key($modVersion->getAttributes(), array_flip(self::FIRST_BUILD_COLUMNS)))
            ->setRelation('modVersion', $modVersion)
            ->save(self::NO_TOUCH);

        HomepageSectionCache::flushModSections();
    }

    /**
     * Handle the ModVersion "updated" event.
     */
    public function updated(ModVersion $modVersion): void
    {
        if ($modVersion->wasChanged('version') && config()->boolean('verification.auto_enabled')) {
            $this->holdCheckableBuilds($modVersion);
        }

        $changes = array_intersect_key($modVersion->getChanges(), array_flip(self::FACADE_COLUMNS));

        if ($changes === []) {
            return;
        }

        $builds = $modVersion->builds()->limit(2)->get();

        if ($builds->count() === 1) {
            $builds->firstOrFail()->fill($changes)->save(self::NO_TOUCH);
        }
    }

    /**
     * Handle the ModVersion "saved" event.
     */
    public function saved(ModVersion $modVersion): void
    {
        $this->dependencyVersionService->resolve($modVersion);

        $this->sptVersionService->resolve($modVersion);
        $this->modVersionBuildService->refreshHeldAt($modVersion);
        $this->modVersionBuildService->syncLegacyColumns($modVersion);
        $this->modVersionBuildService->refreshLatestBuildAt($modVersion);

        $this->updateRelatedSptVersions($modVersion); // After resolving SPT versions.
        $this->updateRelatedMod($modVersion);
        $this->resolveRelatedAddonVersions($modVersion);

        // A new version number can hold every build.
        if ($modVersion->wasChanged(['published_at', 'disabled', 'version'])) {
            HomepageSectionCache::flushModSections();
        }
    }

    /**
     * Handle the ModVersion "deleting" event. Its builds go by foreign key cascade, without model events.
     */
    public function deleting(ModVersion $modVersion): void
    {
        VirusTotalLink::query()
            ->where('linkable_type', ModVersionBuild::class)
            ->whereIn('linkable_id', ModVersionBuild::query()->where('mod_version_id', $modVersion->id)->select('id'))
            ->delete();
    }

    /**
     * Handle the ModVersion "deleted" event.
     */
    public function deleted(ModVersion $modVersion): void
    {
        $this->dependencyVersionService->resolve($modVersion);

        $this->updateRelatedSptVersions($modVersion); // After resolving SPT versions.
        $this->updateRelatedMod($modVersion);
        $this->resolveRelatedAddonVersions($modVersion);

        HomepageSectionCache::flushModSections();
    }

    /**
     * Hold the builds whose files are compared with the version number, disabled ones included: they would otherwise
     * come back unchecked once staff enable them.
     */
    private function holdCheckableBuilds(ModVersion $modVersion): void
    {
        foreach ($modVersion->builds()->get() as $build) {
            $build->setRelation('modVersion', $modVersion);

            if (! $build->isEligibleForVerification()) {
                continue;
            }

            $build->markHeld()->saveQuietly(self::NO_TOUCH);
            $this->buildHoldService->queueCheck($build, VerificationTrigger::DetailsUpdated);
        }
    }

    /**
     * Update properties on related SptVersions.
     */
    private function updateRelatedSptVersions(ModVersion $modVersion): void
    {
        $sptVersions = $modVersion->sptVersions; // These should already be resolved.

        foreach ($sptVersions as $sptVersion) {
            $sptVersion->updateModCount();
        }
    }

    /**
     * Update properties on the related Mod.
     */
    private function updateRelatedMod(ModVersion $modVersion): void
    {
        /** @var Mod|null $mod */
        $mod = $modVersion->mod;
        $mod?->fresh()?->calculateDownloads();
    }

    /**
     * Re-resolve addon versions that may be affected by this mod version change.
     *
     * When a mod version is created, updated, or deleted, addons for that mod may need their compatible version
     * constraints re-evaluated. For example, if an addon has constraint "~2.0.5" and the mod releases version 2.0.6,
     * the addon's resolved compatible versions should automatically include the new version.
     */
    private function resolveRelatedAddonVersions(ModVersion $modVersion): void
    {
        if (! $modVersion->mod_id) {
            return;
        }

        // Find all addon versions for addons that belong to this mod
        // Unscoped, so a save without a signed-in user still reaches unpublished and held addon versions.
        $addonVersions = AddonVersion::query()
            ->withoutGlobalScope(PublishedScope::class)
            ->whereHas('addon', fn (Builder $query): Builder => $query
                ->withoutGlobalScope(PublishedScope::class)
                ->where('mod_id', $modVersion->mod_id))
            ->with(['addon' => fn (Relation $query): Relation => $query->withoutGlobalScope(PublishedScope::class)])
            ->get();

        foreach ($addonVersions as $addonVersion) {
            $this->addonVersionService->resolve($addonVersion);
        }
    }
}
