<?php

declare(strict_types=1);

namespace App\Services\Verification;

use App\Enums\VerificationStatus;
use App\Enums\VerificationTrigger;
use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\Scopes\PublishedScope;
use App\Models\VerificationResult;
use App\Services\AddonVersionService;
use App\Services\ModVersionBuildService;
use App\Support\HomepageSectionCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * Hides a build or addon version until its file passes the check, then makes it public again. Runs in queue jobs too, so
 * parents are loaded without PublishedScope.
 *
 * Changes are made on a row that is read again and locked. The instance a caller passes in only names the row and isn't
 * updated.
 */
final readonly class BuildHoldService
{
    /**
     * Leaves the owners to saveVisibility(), which saves each of them once and in the right order.
     */
    private const array NO_TOUCH = ['touch' => false];

    /**
     * A form saves the version and its builds in another order, so the two can deadlock.
     */
    private const int TRANSACTION_ATTEMPTS = 3;

    public function __construct(
        private ModVersionBuildService $modVersionBuildService,
        private AddonVersionService $addonVersionService,
    ) {}

    /**
     * Everything a check compares the file with. A result counts only while this is still the same.
     *
     * @return array{link: string, virus_total: string, version: string, guid: string, spt_generation: string}
     */
    public function fingerprint(ModVersionBuild|AddonVersion $target): array
    {
        $file = ['link' => $target->link, 'virus_total' => implode(',', $target->linkedScans())];

        // An addon's number and mod aren't checked.
        if ($target instanceof AddonVersion) {
            return [...$file, 'version' => '', 'guid' => '', 'spt_generation' => 'unknown'];
        }

        return [
            ...$file,
            'version' => $target->modVersion->version,
            'guid' => $target->modVersion->modGuid(),
            'spt_generation' => $target->sptGeneration(),
        ];
    }

    public function appliesTo(VerificationResult $result, ModVersionBuild|AddonVersion $target): bool
    {
        $checked = $result->details['checked'] ?? null;

        // Compared key by key, because the database reorders the keys of a stored JSON object and Pint turns == into ===.
        return $result->download_url === $target->link
            && is_array($checked)
            && array_all($this->fingerprint($target), fn (string $value, string $key): bool => ($checked[$key] ?? null) === $value);
    }

    public function hold(ModVersionBuild|AddonVersion $target): void
    {
        DB::transaction(function () use ($target): void {
            $locked = $this->lock($target);

            // Staff can move a build below the checker's minimum SPT version while its check runs.
            if ($locked === null || ($locked instanceof ModVersionBuild && ! ModVersionBuild::canCheckRange($locked->spt_version_constraint))) {
                return;
            }

            $this->saveVisibility($locked->markHeld());
        }, self::TRANSACTION_ATTEMPTS);
    }

    /**
     * Record the outcome of a check on its target, and release a held one that passed. Returns false, changing nothing,
     * when the target has changed since the check started or its build was deleted. A run without a build, or for a
     * deleted addon version, returns true.
     */
    public function conclude(VerificationResult $result, VerificationStatus $status): bool
    {
        $outcome = ['verification_status' => $status, 'last_verified_at' => now()];
        $target = $result->target();

        if ($target === null) {
            // The version's other builds have their own files, so a deleted build's outcome must not end up on it.
            if ($result->mod_version_build_id !== null) {
                return false;
            }

            /** @var ModVersion|AddonVersion|null $verifiable */
            $verifiable = $result->verifiable;
            $verifiable?->updateQuietly($outcome);

            return true;
        }

        return DB::transaction(function () use ($result, $status, $outcome, $target): bool {
            $locked = $this->lock($target);

            if ($locked === null || ! $this->appliesTo($result, $locked)) {
                return false;
            }

            $locked->fill($outcome);

            if ($status === VerificationStatus::Passed && $locked->isHeld()) {
                $this->saveVisibility($locked->fill(['held_at' => null]));

                return true;
            }

            $locked->saveQuietly();

            if ($locked instanceof ModVersionBuild) {
                $this->modVersionBuildService->syncLegacyColumns($locked->modVersion);
            }

            return true;
        }, self::TRANSACTION_ATTEMPTS);
    }

    /**
     * Check the current file when a finished result no longer applies to it. A run that never got to record what it
     * checked is left to the hourly job, or a broken setup would queue the next run for ever.
     */
    public function recheck(VerificationResult $result): void
    {
        $target = $result->target();

        if ($target !== null && isset($result->details['checked']) && ! $this->appliesTo($result, $target)) {
            VerificationResult::dispatchFor($target, VerificationTrigger::DetailsUpdated);
        }
    }

    /**
     * Queue the check that follows a change. A disabled target gets none; if it is held, the hourly job checks it once it
     * is enabled again.
     */
    public function queueCheck(ModVersionBuild|AddonVersion $target, VerificationTrigger $trigger): void
    {
        if (! config()->boolean('verification.auto_enabled') || $target->link === '' || $target->disabled) {
            return;
        }

        if ($target instanceof ModVersionBuild && $target->modVersion->disabled) {
            return;
        }

        VerificationResult::dispatchFor($target, $trigger);
    }

    /**
     * Release a held target whose last check passed, leave it after one that failed, and check it again otherwise.
     */
    public function settleHeld(ModVersionBuild|AddonVersion $target): void
    {
        // Callers load these in batches, so this one may have changed or been deleted since.
        $target = $target->fresh();

        if ($target === null || $target->held_at === null) {
            return;
        }

        // A result from before the hold may be about a file that has been swapped since, behind the same link.
        $latest = $target->latestCompletedVerificationResult;
        $status = $latest?->completed_at?->gte($target->held_at) === true && $this->appliesTo($latest, $target)
            ? $latest->status
            : null;

        if ($latest instanceof VerificationResult && $status === VerificationStatus::Passed) {
            $this->conclude($latest, $status);
        } elseif ($status !== VerificationStatus::Failed) {
            VerificationResult::dispatchFor($target, VerificationTrigger::Retry);
        }
    }

    /**
     * Rebuild a version's SPT list, held_at and search entry from its builds, for when held_at disagrees with them.
     */
    public function repairVersion(ModVersion $version): void
    {
        DB::transaction(function () use ($version): void {
            $locked = ModVersion::query()
                ->withoutGlobalScope(PublishedScope::class)
                ->whereKey($version->id)
                ->lockForUpdate()
                ->first();

            if ($locked !== null) {
                $this->saveVersionVisibility($locked);
            }
        }, self::TRANSACTION_ATTEMPTS);
    }

    /**
     * Has to be the first statement of its transaction. On MySQL a plain read before it would fix the snapshot, and the
     * version read after it could then be older than the locked row.
     */
    private function lock(ModVersionBuild|AddonVersion $target): ModVersionBuild|AddonVersion|null
    {
        return $target->newQueryWithoutScopes()->whereKey($target->id)->lockForUpdate()->first();
    }

    /**
     * Save a locked target that was just held or released, with everything the public pages read from it. One
     * transaction covers it all, because nothing would repair a build that is released on a version that is still hidden.
     */
    private function saveVisibility(ModVersionBuild|AddonVersion $target): void
    {
        $target->saveQuietly(self::NO_TOUCH);

        if ($target instanceof AddonVersion) {
            $this->addonVersionService->resolve($target);
            $this->touchAfterCommit($target->addon());
        } else {
            $this->saveVersionVisibility($target->modVersion);
        }
    }

    private function saveVersionVisibility(ModVersion $version): void
    {
        // Saving the version rebuilds its SPT list and held_at.
        $version->updateTimestamps()->save(self::NO_TOUCH);

        HomepageSectionCache::flushModSections();

        $this->touchAfterCommit($version->mod());
    }

    /**
     * @param  BelongsTo<covariant Mod|Addon, covariant Model>  $owner
     */
    private function touchAfterCommit(BelongsTo $owner): void
    {
        // The touch updates the search entry, which must not be built from rows that could still be rolled back.
        DB::afterCommit(function () use ($owner): void {
            $owner->withoutGlobalScope(PublishedScope::class)->first()?->touch();
        });
    }
}
