<?php

declare(strict_types=1);

namespace App\Observers;

use App\Enums\VerificationTrigger;
use App\Models\ModVersionBuild;
use App\Services\Verification\BuildHoldService;
use App\Support\HomepageSectionCache;
use Illuminate\Support\Facades\DB;

final readonly class ModVersionBuildObserver
{
    public function __construct(private BuildHoldService $buildHoldService) {}

    /**
     * Handle the ModVersionBuild "creating" event.
     */
    public function creating(ModVersionBuild $build): void
    {
        if (config()->boolean('verification.auto_enabled') && ModVersionBuild::canCheckRange($build->spt_version_constraint)) {
            $build->markHeld();
        }
    }

    /**
     * Handle the ModVersionBuild "created" event.
     */
    public function created(ModVersionBuild $build): void
    {
        $this->buildHoldService->queueCheck($build, VerificationTrigger::Upload);
    }

    /**
     * Handle the ModVersionBuild "updating" event. The build is held in the same write, because a nested quiet save here
     * would sync the original and stop the build from touching its version.
     */
    public function updating(ModVersionBuild $build): void
    {
        $linkChanged = $build->isDirty('link');

        if ($linkChanged) {
            $build->forgetFile();
        }

        if (! $linkChanged && ! $this->folderRulesChanged($build)) {
            return;
        }

        if (! ModVersionBuild::canCheckRange($build->spt_version_constraint)) {
            // No check covers it any more, so nothing else would release it.
            $build->fill(['held_at' => null, 'verification_status' => null, 'last_verified_at' => null]);
        } elseif (config()->boolean('verification.auto_enabled')) {
            $build->markHeld();
        }
    }

    /**
     * Handle the ModVersionBuild "updated" event.
     */
    public function updated(ModVersionBuild $build): void
    {
        if ($build->wasChanged('link')) {
            $this->buildHoldService->queueCheck($build, VerificationTrigger::LinkUpdated);
        } elseif ($build->wasChanged('held_at') && $build->isHeld()) {
            $this->buildHoldService->queueCheck($build, VerificationTrigger::DetailsUpdated);
        }
    }

    /**
     * Handle the ModVersionBuild "saved" event.
     */
    public function saved(ModVersionBuild $build): void
    {
        if ($build->wasRecentlyCreated || $build->wasChanged(['disabled', 'held_at'])) {
            HomepageSectionCache::flushModSections();
        }
    }

    /**
     * Handle the ModVersionBuild "deleting" event.
     */
    public function deleting(ModVersionBuild $build): void
    {
        $build->virusTotalLinks()->delete();

        // Read from the row: downloads counted since the build was loaded aren't in the model.
        $downloads = DB::table('mod_version_builds')->where('id', $build->id)->value('downloads');

        DB::table('mod_versions')->where('id', $build->mod_version_id)->decrement('downloads', is_numeric($downloads) ? (int) $downloads : 0);
    }

    /**
     * Handle the ModVersionBuild "deleted" event.
     */
    public function deleted(ModVersionBuild $build): void
    {
        // Eloquent touches owners before the row is deleted, so the version re-resolves once more without the build.
        $build->modVersion->touch();

        HomepageSectionCache::flushModSections();
    }

    /**
     * Whether the new SPT range has the file checked against other folder rules than the old one.
     */
    private function folderRulesChanged(ModVersionBuild $build): bool
    {
        if (! $build->isDirty('spt_version_constraint')) {
            return false;
        }

        $before = new ModVersionBuild(['spt_version_constraint' => $build->getOriginal('spt_version_constraint')]);

        return $before->sptGeneration() !== $build->sptGeneration();
    }
}
