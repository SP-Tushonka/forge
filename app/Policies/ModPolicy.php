<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\CollaboratorPermission;
use App\Enums\PublishingBlockKind;
use App\Models\Mod;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

final class ModPolicy
{
    /**
     * Determine whether the user can view multiple models.
     */
    public function viewAny(?User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can view a specific model.
     */
    public function view(?User $user, Mod $mod): bool
    {
        // Only mods/admins can view disabled mods. Everyone else is denied immediately.
        if ($mod->disabled) {
            return $user?->isModOrAdmin() ?? false;
        }

        // Check if mod is published and not scheduled for future
        if (! $mod->published_at || $mod->published_at->isFuture()) {
            $isPrivilegedUser = $user instanceof User && ($mod->isCollaborator($user) || $user->isModOrAdmin());
            if (! $isPrivilegedUser) {
                return false;
            }
        }

        // For non-privileged users, check if mod is publicly visible
        $isPrivilegedUser = $user instanceof User && ($mod->isCollaborator($user) || $user->isModOrAdmin());

        return $isPrivilegedUser || $mod->isPubliclyVisible();
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): Response
    {
        if ($user->isBlockedFromPublishing(PublishingBlockKind::Mod)) {
            return Response::deny(PublishingBlockKind::Mod->blockedMemberMessage());
        }

        return $user->hasMfaEnabled()
            ? Response::allow()
            : Response::deny(__('Your account must have MFA enabled to create a new mod.'));
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Mod $mod): bool
    {
        // Must have verified email address
        if (! $user->hasVerifiedEmail()) {
            return false;
        }

        if ($user->isModOrAdmin()) {
            return true;
        }

        return $mod->collaboratorCan($user, CollaboratorPermission::EditDetails);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Mod $mod): bool
    {
        // Must have verified email address
        if (! $user->hasVerifiedEmail()) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        return $mod->owner?->id === $user->id;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, Mod $mod): bool
    {
        return false;
    }

    /**
     * Determine whether the user can download the mod.
     * Blocked users can still download mods.
     */
    public function download(?User $user, Mod $mod): bool
    {
        // Check if mod can be viewed first. Allow downloads even if blocked.
        return $this->view($user, $mod);
    }

    /**
     * Determine whether the user can endorse the mod.
     */
    public function endorse(User $user, Mod $mod): Response
    {
        if (! $user->hasVerifiedEmail()) {
            return Response::deny(__('You must verify your email address before endorsing a mod.'));
        }

        if ($mod->isCollaborator($user)) {
            return Response::deny(__('You cannot endorse your own mod.'));
        }

        $minAgeDays = config()->integer('endorsements.min_account_age_days', 7);

        if ($user->created_at->isAfter(now()->subDays($minAgeDays))) {
            return Response::deny(__('Your account must be at least :days days old to endorse a mod.', [
                'days' => $minAgeDays,
            ]));
        }

        return Response::allow();
    }

    /**
     * Determine whether the user can react to the mod.
     *
     * Mirrors endorse() on verification and self-reaction, but deliberately omits the account-age gate: an endorsement
     * is a quality signal worth protecting, whereas a reaction is lightweight expression already covered by the rate
     * limit. Self-reaction is blocked for consistency with CommentPolicy::react().
     */
    public function react(User $user, Mod $mod): Response
    {
        if (! $user->hasVerifiedEmail()) {
            return Response::deny(__('You must verify your email address before reacting.'));
        }

        if ($mod->isCollaborator($user)) {
            return Response::deny(__('You cannot react to your own mod.'));
        }

        return Response::allow();
    }

    /**
     * Determine whether the user can subscribe to the mod's new versions. Its team releases them.
     */
    public function subscribe(User $user, Mod $mod): Response
    {
        if ($mod->isCollaborator($user)) {
            return Response::deny(__('You cannot subscribe to your own mod.'));
        }

        return $this->view($user, $mod) ? Response::allow() : Response::deny();
    }

    /**
     * Determine whether the user can ignore the mod. Its team cannot hide their own work.
     */
    public function ignore(User $user, Mod $mod): Response
    {
        if ($mod->isCollaborator($user)) {
            return Response::deny(__('You cannot ignore your own mod.'));
        }

        return $this->view($user, $mod) ? Response::allow() : Response::deny();
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, Mod $mod): bool
    {
        return false;
    }

    /**
     * Determine whether the user can disable the model.
     */
    public function disable(User $user, Mod $mod): bool
    {
        // Must have verified email address
        if (! $user->hasVerifiedEmail()) {
            return false;
        }

        return $user->isModOrAdmin();
    }

    /**
     * Determine whether the user can enable the model.
     */
    public function enable(User $user, Mod $mod): bool
    {
        // Must have verified email address
        if (! $user->hasVerifiedEmail()) {
            return false;
        }

        return $user->isModOrAdmin();
    }

    /**
     * Determine whether the user can unpublish the model.
     */
    public function unpublish(User $user, Mod $mod): bool
    {
        // Must have verified email address
        if (! $user->hasVerifiedEmail()) {
            return false;
        }

        return $mod->collaboratorCan($user, CollaboratorPermission::EditDetails);
    }

    /**
     * Determine whether the user can publish the model.
     */
    public function publish(User $user, Mod $mod): bool
    {
        // Must have verified email address
        if (! $user->hasVerifiedEmail()) {
            return false;
        }

        return $mod->collaboratorCan($user, CollaboratorPermission::EditDetails) && ! $mod->publishingRefused();
    }

    /**
     * Determine whether the user can feature the model.
     */
    public function feature(User $user, Mod $mod): bool
    {
        // Must have verified email address
        if (! $user->hasVerifiedEmail()) {
            return false;
        }

        return $user->isAdmin();
    }

    /**
     * Determine whether the user can enable the model.
     */
    public function unfeature(User $user, Mod $mod): bool
    {
        // Must have verified email address
        if (! $user->hasVerifiedEmail()) {
            return false;
        }

        return $user->isAdmin();
    }

    /**
     * Determine whether the user can transfer or clear the mod's owner.
     *
     * Admin-only: reassigning a mod moves every download, endorsement and comment badge on it to
     * a different account, and clearing the owner returns the mod to the claimable pool.
     */
    public function manageOwnership(User $user, Mod $mod): bool
    {
        if (! $user->hasVerifiedEmail()) {
            return false;
        }

        return $user->isAdmin();
    }

    /**
     * Every member sees the action menu. Each item in it is authorized on its own.
     */
    public function viewActions(User $user, Mod $mod): bool
    {
        return $mod->isCollaborator($user);
    }

    /**
     * Determine whether the user can view the mod's stats: its owner, members holding View stats, and staff
     * administrators. Moderators are deliberately excluded.
     */
    public function viewStats(User $user, Mod $mod): bool
    {
        if (! $user->hasVerifiedEmail()) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        return $mod->collaboratorCan($user, CollaboratorPermission::ViewStats);
    }

    /**
     * Determine whether the user can report a mod.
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

        // The mod's team cannot report their own mod.
        if ($reportable instanceof Mod && $reportable->isCollaborator($user)) {
            return false;
        }

        // Check if the reportable model has the required method.
        if (! method_exists($reportable, 'hasBeenReportedBy')) {
            return false;
        }

        // User cannot report the same item more than once.
        return ! $reportable->hasBeenReportedBy($user->id);
    }
}
