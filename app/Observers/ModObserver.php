<?php

declare(strict_types=1);

namespace App\Observers;

use App\Contracts\DependencyResolver;
use App\Enums\VerificationTrigger;
use App\Jobs\TombstoneModInListsJob;
use App\Models\Mod;
use App\Models\ModIssue;
use App\Models\ModListItem;
use App\Models\ModVersionBuild;
use App\Models\SptVersion;
use App\Services\ThumbnailService;
use App\Services\Verification\BuildHoldService;
use App\Support\HomepageSectionCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

final readonly class ModObserver
{
    public function __construct(
        private DependencyResolver $dependencyVersionService,
        private ThumbnailService $thumbnailService,
        private BuildHoldService $buildHoldService,
    ) {}

    /**
     * Handle the Mod "created" event.
     */
    public function created(): void
    {
        HomepageSectionCache::flushModSections();
    }

    /**
     * Once a mod is published again, by whatever route, the audit's mark no longer applies.
     */
    public function saving(Mod $mod): void
    {
        $mod->guardPublishDate();

        if ($mod->published_at !== null) {
            $mod->license_unpublished_at = null;
        }
    }

    /**
     * Handle the Mod "saved" event.
     */
    public function saved(Mod $mod): void
    {
        foreach ($mod->versions as $modVersion) {
            $this->dependencyVersionService->resolve($modVersion);
        }

        $this->updateRelatedSptVersions($mod);

        // When the author flips lists_disabled from false to true, prune the mod (and its addons) from every
        // non-Favourites list via a queued job.
        if ($mod->wasChanged('lists_disabled') && $mod->lists_disabled === true) {
            dispatch(new TombstoneModInListsJob($mod->id));
        }

        if ($mod->wasChanged('guid')) {
            $this->recheckHeldBuilds($mod);
        }

        if ($mod->wasChanged(['featured', 'disabled', 'published_at'])) {
            HomepageSectionCache::flushModSections();
        }
    }

    /**
     * Handle the Mod "deleted" event.
     */
    public function deleted(Mod $mod): void
    {
        $this->updateRelatedSptVersions($mod);

        HomepageSectionCache::flushModSections();
    }

    /**
     * Handle the Mod "deleting" event.
     */
    public function deleting(Mod $mod): void
    {
        // Remove the mod's thumbnail image and its variants from storage if they exist.
        $disk = config()->string('filesystems.asset_upload', 'public');
        if ($mod->thumbnail && Storage::disk($disk)->exists($mod->thumbnail)) {
            Storage::disk($disk)->delete($mod->thumbnail);
        }

        $this->thumbnailService->deleteVariants($disk, $mod->thumbnail_variants);

        // Polymorphic relations are not cascaded by the DB; remove list references here.
        ModListItem::query()
            ->where('listable_type', Mod::class)
            ->where('listable_id', $mod->id)
            ->delete();

        // The team is polymorphic, so the DB cannot cascade it; grants follow their membership by FK.
        $mod->memberships()->delete();
        $mod->collaboratorInvitations()->delete();
        $mod->commentBans()->delete();

        // The mod_issues cascade would skip ModIssue's forceDeleting hook and orphan the issues' comments.
        ModIssue::withTrashed()->where('mod_id', $mod->id)->each(function (ModIssue $issue): void {
            $issue->forceDelete();
        });
    }

    /**
     * Check held builds against the new GUID. Live ones stay as they are: their files were made with the old GUID.
     */
    private function recheckHeldBuilds(Mod $mod): void
    {
        $builds = ModVersionBuild::query()
            ->whereNotNull('held_at')
            ->whereHas('modVersion', fn (Builder $query): Builder => $query->where('mod_id', $mod->id))
            ->with('modVersion')
            ->get();

        foreach ($builds as $build) {
            $this->buildHoldService->queueCheck($build, VerificationTrigger::DetailsUpdated);
        }
    }

    /**
     * Update properties on related SptVersions.
     */
    private function updateRelatedSptVersions(Mod $mod): void
    {
        /** @var Collection<int, SptVersion> $sptVersions */
        $sptVersions = $mod->versions->flatMap->sptVersions->unique();

        foreach ($sptVersions as $sptVersion) {
            $sptVersion->updateModCount();
        }
    }
}
