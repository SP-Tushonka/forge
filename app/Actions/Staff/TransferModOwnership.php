<?php

declare(strict_types=1);

namespace App\Actions\Staff;

use App\Actions\DiscordThreads\EndModDiscordThreads;
use App\Enums\ModOwnershipChange;
use App\Enums\PublishingBlockKind;
use App\Enums\TrackingEventType;
use App\Exceptions\StaffActionException;
use App\Facades\Track;
use App\Models\Mod;
use App\Models\User;
use App\Notifications\ModOwnershipChangedNotification;
use App\Services\ModeratorChatService;
use App\Support\StaffActionLimiter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Move a mod to a different owner. Every download, endorsement and comment badge on the mod
 * follows it, so this is admin-only and rate limited alongside the destructive account actions.
 */
final class TransferModOwnership
{
    public function execute(User $staff, Mod $mod, User $newOwner, bool $keepPreviousAsAuthor, string $reason, string $userMessage): void
    {
        Gate::forUser($staff)->authorize('manageOwnership', $mod);

        $mod->loadMissing(['owner', 'collaborators']);

        $this->guard($mod, $newOwner);

        if (StaffActionLimiter::tooManyAttempts($staff)) {
            throw StaffActionException::because('Too many staff actions. Try again in '.StaffActionLimiter::availableIn($staff).' seconds.');
        }

        StaffActionLimiter::hit($staff);

        $previousOwner = $mod->owner;

        DB::transaction(function () use ($mod, $newOwner, $previousOwner, $keepPreviousAsAuthor): void {
            // The mod row before its team rows, the order every team write locks in, so this can't deadlock with them.
            Mod::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($mod->id);

            $mod->owner_id = $newOwner->id;
            // Otherwise a mod unpublished by the previous owner's block would stay tied to that block.
            $mod->pre_block_published_at = null;
            $mod->save();

            resolve(EndModDiscordThreads::class)->execute($mod);

            // A user is either the owner or a member, never both.
            $mod->memberships()->where('user_id', $newOwner->id)->delete();
            $mod->collaboratorInvitations()->where('user_id', $newOwner->id)->delete();
            $mod->commentBans()->where('user_id', $newOwner->id)->delete();

            if ($keepPreviousAsAuthor && $previousOwner instanceof User) {
                $mod->addCollaborator($previousOwner);
            }
        });

        $mod->unsetRelation('collaborators');

        // After commit: a request during the transaction could have cached the old ids again.
        Mod::forgetCollaboratorCaches($newOwner->id);

        if ($previousOwner instanceof User) {
            Mod::forgetCollaboratorCaches($previousOwner->id);
        }

        $event = Track::eventSync(
            TrackingEventType::MOD_OWNERSHIP_TRANSFER,
            $mod,
            ['previous_owner_id' => $previousOwner?->id, 'new_owner_id' => $newOwner->id],
            isModerationAction: true,
            reason: $reason,
        );

        if ($previousOwner instanceof User) {
            resolve(ModeratorChatService::class)->postActionEntry($event, $mod, $userMessage, collect([$previousOwner]));
        }

        $newOwner->notify(new ModOwnershipChangedNotification(
            ModOwnershipChange::Transferred,
            $mod->name,
            $mod->detail_url,
            isNewOwner: true,
            reason: $reason,
        ));
    }

    /**
     * Refusals, in the order a staff member is most likely to hit them.
     */
    private function guard(Mod $mod, User $newOwner): void
    {
        throw_if(
            $newOwner->id === $mod->owner_id,
            StaffActionException::because('That user already owns this mod.')
        );

        throw_if(
            $newOwner->isBanned(),
            StaffActionException::because('Cannot transfer ownership to a banned account.')
        );

        throw_if(
            $newOwner->isBlockedFromPublishing(PublishingBlockKind::Mod),
            StaffActionException::because('Cannot transfer ownership to an account that is blocked from mods.')
        );

        // A locked account keeps an undeliverable "@unclaimed.invalid" address with a null
        // email_verified_at (DetachUserEmail), so it can never verify again. ModPolicy::update
        // also requires a verified email, so handing a mod to such an account orphans it.
        throw_if(
            ! $newOwner->hasVerifiedEmail(),
            StaffActionException::because('Cannot transfer ownership to an account with an unverified email address.')
        );

        foreach ($mod->collaborators as $member) {
            if ($newOwner->hasBlocked($member->id) || $newOwner->isBlockedBy($member->id)) {
                throw StaffActionException::because(
                    $member->name.' is a collaborator on this mod and has a block relationship with the new owner.'
                );
            }
        }
    }
}
