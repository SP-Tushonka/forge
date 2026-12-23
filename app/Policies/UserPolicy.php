<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

final class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return false;
    }

    public function view(?User $userCurrent, User $userResource): bool
    {
        // Allow viewing if not logged in
        if (! $userCurrent instanceof User) {
            return true;
        }

        // Prevent viewing only if the profile owner has blocked the viewer
        // The blocker can still view the blocked user's profile
        return ! $userResource->hasBlocked($userCurrent);
    }

    /**
     * Determine whether the user can view disabled mods on a user page. This is only allowed for the user that owns the
     * user page, moderators, and administrators.
     */
    public function viewDisabledUserMods(?User $user, User $userPageOwner): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        if ($user->isModOrAdmin()) {
            return true;
        }

        return $user->id === $userPageOwner->id;
    }

    /**
     * Determine whether the user can view disabled addons on a user page. This is allowed for moderators,
     * administrators, the profile owner, and any authors of addons on the profile.
     */
    public function viewDisabledUserAddons(?User $user, User $userPageOwner): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        if ($user->isModOrAdmin()) {
            return true;
        }

        return $user->id === $userPageOwner->id;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, User $model): bool
    {
        return false;
    }

    public function delete(User $user, User $model): bool
    {
        return false;
    }

    public function restore(User $user, User $model): bool
    {
        return false;
    }

    public function forceDelete(User $user, User $model): bool
    {
        return false;
    }

    /**
     * Determine whether the user can report a user.
     *
     * Authentication and email verification are required.
     */
    public function report(User $user, Model $reportable): bool
    {
        // Must have verified email address
        if (! $user->hasVerifiedEmail()) {
            return false;
        }

        // Moderators and administrators cannot create reports.
        if ($user->isModOrAdmin()) {
            return false;
        }

        // Check if the reportable model has the required method.
        if (! method_exists($reportable, 'hasBeenReportedBy')) {
            return false;
        }

        // User cannot report the same item more than once.
        return ! $reportable->hasBeenReportedBy($user->id);
    }

    /**
     * Determine whether the user can ban another user.
     *
     * Staff can ban any non-staff user.
     * Senior Moderators can ban regular users and Moderators, but not:
     * - Staff members
     * - Other Senior Moderators
     * - Themselves
     */
    public function ban(User $user, User $targetUser): bool
    {
        // Cannot ban yourself
        if ($user->id === $targetUser->id) {
            return false;
        }

        // Staff can ban anyone except other staff
        if ($user->isAdmin()) {
            return ! $targetUser->isAdmin();
        }

        // Senior Moderators can ban regular users and Moderators only
        if ($user->isSeniorMod()) {
            // Cannot ban Staff
            if ($targetUser->isAdmin()) {
                return false;
            }

            // Cannot ban other Senior Moderators. Can ban Moderators and regular users.
            return ! $targetUser->isSeniorMod();
        }

        // Moderators and regular users cannot ban
        return false;
    }

    /**
     * Determine whether the user can unban another user.
     *
     * Uses the same authorization logic as ban since unbanning requires the same administrative privileges.
     */
    public function unban(User $user, User $targetUser): bool
    {
        return $this->ban($user, $targetUser);
    }

    /**
     * Determine whether the user can warn another user.
     *
     * Staff can warn anyone except other staff. Senior Moderators can warn Moderators and regular users. Moderators
     * can warn regular users only. Nobody can warn themselves or a permanently banned user.
     */
    public function warn(User $user, User $target): bool
    {
        if ($user->id === $target->id || ! $user->isModOrAdmin() || $target->isPermanentlyBanned()) {
            return false;
        }

        if ($user->isAdmin()) {
            return ! $target->isAdmin();
        }

        if ($user->isSeniorMod()) {
            return ! $target->isAdmin() && ! $target->isSeniorMod();
        }

        return ! $target->isModOrAdmin();
    }

    /**
     * Determine whether the user can see a user's warnings: the user themselves and every moderator role.
     */
    public function viewWarnings(User $user, User $target): bool
    {
        return $user->id === $target->id || $user->isModOrAdmin();
    }

    /**
     * Staff only. Moderators and staff can't be blocked, because their role lets them edit any mod.
     */
    public function blockFromPublishing(User $user, User $target): bool
    {
        return $user->id !== $target->id && $user->isAdmin() && ! $target->isModOrAdmin();
    }

    /**
     * Whoever holds a block can have it lifted, including someone given a role after being blocked.
     */
    public function unblockFromPublishing(User $user, User $target): bool
    {
        return $user->id !== $target->id && $user->isAdmin();
    }

    public function viewPublishingBlocks(User $user, User $target): bool
    {
        return $user->id === $target->id || $user->isModOrAdmin();
    }

    /**
     * Determine if the user can initiate a chat with another user.
     * This is used for showing the "Chat" button on profiles.
     */
    public function initiateChat(User $user, User $target): bool
    {
        // Cannot message yourself
        if ($user->id === $target->id) {
            return false;
        }

        // Cannot message users who haven't verified their email
        if ($target->email_verified_at === null) {
            return false;
        }

        // Cannot message banned users
        if ($target->isBanned()) {
            return false;
        }

        // Staff members (mod, sr mod, admin) can always initiate chat
        if ($user->isModOrAdmin()) {
            return true;
        }

        // Cannot message if blocked by the target user
        if ($user->isBlockedBy($target)) {
            return false;
        }

        // Cannot message users you have blocked (to avoid confusion)
        return ! $user->hasBlocked($target);
    }

    /**
     * Determine whether the user can ignore another user's mods, addons and lists. Staff can be ignored too, since
     * it only changes what the ignoring user sees.
     */
    public function ignoreContent(User $user, User $target): Response
    {
        return $user->id === $target->id
            ? Response::deny(__('You cannot ignore yourself.'))
            : Response::allow();
    }

    public function changeEmail(User $user, User $model): bool
    {
        return $this->canManageAccount($user, $model);
    }

    public function removeEmail(User $user, User $model): bool
    {
        return $this->canManageAccount($user, $model);
    }

    public function sendPasswordReset(User $user, User $model): bool
    {
        return $this->canManageAccount($user, $model);
    }

    public function invalidatePassword(User $user, User $model): bool
    {
        return $this->canManageAccount($user, $model);
    }

    public function removeTwoFactor(User $user, User $model): bool
    {
        return $this->canManageAccount($user, $model);
    }

    public function unlinkDiscord(User $user, User $model): bool
    {
        return $this->canManageAccount($user, $model);
    }

    public function lockAccount(User $user, User $model): bool
    {
        return $this->canManageAccount($user, $model);
    }

    public function removePhotos(User $user, User $model): bool
    {
        return $this->canManageAccount($user, $model);
    }

    public function editProfile(User $user, User $model): bool
    {
        return $this->canManageAccount($user, $model);
    }

    /**
     * Staff-only account administration. Never against yourself, never against another staff member.
     */
    private function canManageAccount(User $user, User $model): bool
    {
        if ($user->id === $model->id) {
            return false;
        }

        if (! $user->isAdmin()) {
            return false;
        }

        return ! $model->isAdmin();
    }
}
