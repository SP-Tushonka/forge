<?php

declare(strict_types=1);

namespace App\Observers;

use App\Enums\VerificationTrigger;
use App\Models\Addon;
use App\Models\AddonVersion;
use App\Services\AddonVersionService;
use App\Services\Verification\BuildHoldService;

final readonly class AddonVersionObserver
{
    public function __construct(
        private AddonVersionService $addonVersionService,
        private BuildHoldService $buildHoldService,
    ) {}

    /**
     * Handle the AddonVersion "creating" event.
     */
    public function creating(AddonVersion $addonVersion): void
    {
        if (config()->boolean('verification.auto_enabled')) {
            $addonVersion->markHeld();
        }
    }

    /**
     * Handle the AddonVersion "created" event.
     */
    public function created(AddonVersion $addonVersion): void
    {
        $this->addonVersionService->resolve($addonVersion);

        $this->updateRelatedAddon($addonVersion);

        $this->buildHoldService->queueCheck($addonVersion, VerificationTrigger::Upload);
    }

    /**
     * Handle the AddonVersion "updating" event. The version is held in the same write, because a nested quiet save here
     * would sync the original and stop the version from touching its addon.
     */
    public function updating(AddonVersion $addonVersion): void
    {
        if (! $addonVersion->isDirty('link')) {
            return;
        }

        $addonVersion->forgetFile();

        if (config()->boolean('verification.auto_enabled')) {
            $addonVersion->markHeld();
        }
    }

    /**
     * Handle the AddonVersion "updated" event.
     */
    public function updated(AddonVersion $addonVersion): void
    {
        // Only re-resolve if the constraint changed
        if ($addonVersion->wasChanged('mod_version_constraint')) {
            $this->addonVersionService->resolve($addonVersion);
        }

        $this->updateRelatedAddon($addonVersion);

        if ($addonVersion->wasChanged('link')) {
            $this->buildHoldService->queueCheck($addonVersion, VerificationTrigger::LinkUpdated);
        } elseif ($addonVersion->wasChanged('held_at') && $addonVersion->isHeld()) {
            $this->buildHoldService->queueCheck($addonVersion, VerificationTrigger::DetailsUpdated);
        }
    }

    /**
     * Handle the AddonVersion "deleted" event.
     */
    public function deleted(AddonVersion $addonVersion): void
    {
        $this->updateRelatedAddon($addonVersion);
    }

    /**
     * Update properties on the related Addon.
     */
    private function updateRelatedAddon(AddonVersion $addonVersion): void
    {
        /** @var Addon|null $addon */
        $addon = $addonVersion->addon;
        $addon?->calculateDownloads();
    }
}
