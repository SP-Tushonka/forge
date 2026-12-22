<?php

declare(strict_types=1);

namespace App\Observers;

use App\Enums\VerificationTrigger;
use App\Models\ModVersionBuild;
use App\Models\VerificationResult;
use App\Support\HomepageSectionCache;
use Illuminate\Support\Facades\DB;

final class ModVersionBuildObserver
{
    /**
     * Handle the ModVersionBuild "created" event.
     */
    public function created(ModVersionBuild $build): void
    {
        $this->dispatchVerification($build, VerificationTrigger::Upload);
    }

    /**
     * Handle the ModVersionBuild "updating" event. The stale verification status is cleared in the same write, because
     * a nested quiet save here would sync the original and stop the build from touching its version.
     */
    public function updating(ModVersionBuild $build): void
    {
        if ($build->isDirty('link')) {
            $build->verification_status = null;
            $build->last_verified_at = null;
        }
    }

    /**
     * Handle the ModVersionBuild "updated" event.
     */
    public function updated(ModVersionBuild $build): void
    {
        if ($build->wasChanged('link')) {
            $this->dispatchVerification($build, VerificationTrigger::LinkUpdated);
        }
    }

    /**
     * Handle the ModVersionBuild "saved" event.
     */
    public function saved(ModVersionBuild $build): void
    {
        if ($build->wasRecentlyCreated || $build->wasChanged('disabled')) {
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
     * Dispatch a file verification for the build when automatic verification is enabled and the build has a
     * downloadable link and neither it nor its version is disabled.
     */
    private function dispatchVerification(ModVersionBuild $build, VerificationTrigger $trigger): void
    {
        if (! config()->boolean('verification.auto_enabled')) {
            return;
        }

        if ($build->link === '' || $build->disabled || $build->modVersion->disabled) {
            return;
        }

        VerificationResult::dispatchFor($build, $trigger);
    }
}
