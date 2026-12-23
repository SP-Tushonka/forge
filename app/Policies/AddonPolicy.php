<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\CollaboratorPermission;
use App\Enums\PublishingBlockKind;
use App\Models\Addon;
use App\Models\Mod;
use App\Models\Scopes\PublishedScope;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

final class AddonPolicy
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
    public function view(?User $user, Addon $addon): bool
    {
        // Only mods/admins can view disabled addons
        if ($addon->disabled) {
            return $user?->isModOrAdmin() ?? false;
        }

        // For non-privileged users, check if addon is publicly visible
        $isPrivilegedUser = $user instanceof User && ($addon->isCollaborator($user) || $user->isModOrAdmin());
        if (! $isPrivilegedUser) {
            if (! $addon->isPubliclyVisible()) {
                return false;
            }

            // Check if parent mod is publicly visible
            // PublishedScope hides an unpublished parent from the plain relation, which would skip this check.
            $parent = $addon->mod_id === null
                ? null
                : ($addon->mod ?? $addon->mod()->withoutGlobalScope(PublishedScope::class)->first());
            if ($parent && ! $parent->isPubliclyVisible()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user, Mod $mod): Response
    {
        if ($user->isBlockedFromPublishing(PublishingBlockKind::Addon)) {
            return Response::deny(PublishingBlockKind::Addon->blockedMemberMessage());
        }

        // Must have MFA enabled
        if (! $user->hasMfaEnabled()) {
            return Response::deny(__('Your account must have MFA enabled to create a new addon.'));
        }

        // Mod must allow addons
        if (! $mod->addons_enabled) {
            return Response::deny(__('This mod does not allow addons.'));
        }

        return Response::allow();
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Addon $addon): bool
    {
        // Must have verified email address
        if (! $user->hasVerifiedEmail()) {
            return false;
        }

        if ($user->isModOrAdmin()) {
            return true;
        }

        return $addon->collaboratorCan($user, CollaboratorPermission::EditDetails);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Addon $addon): bool
    {
        // Must have verified email address
        if (! $user->hasVerifiedEmail()) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        return $addon->owner_id === $user->id;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, Addon $addon): bool
    {
        return false;
    }

    /**
     * Determine whether the user can download the addon.
     * Blocked users can still download addons.
     */
    public function download(?User $user, Addon $addon): bool
    {
        // Check if addon can be viewed first. Allow downloads even if blocked.
        return $this->view($user, $addon);
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, Addon $addon): bool
    {
        return false;
    }

    /**
     * Determine whether the user can disable the model.
     */
    public function disable(User $user, Addon $addon): bool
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
    public function enable(User $user, Addon $addon): bool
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
    public function unpublish(User $user, Addon $addon): bool
    {
        // Must have verified email address
        if (! $user->hasVerifiedEmail()) {
            return false;
        }

        return $addon->collaboratorCan($user, CollaboratorPermission::EditDetails);
    }

    /**
     * Determine whether the user can publish the model.
     */
    public function publish(User $user, Addon $addon): Response
    {
        if (! $user->hasVerifiedEmail()) {
            return Response::deny(__('You must verify your email address.'));
        }

        if (! $addon->collaboratorCan($user, CollaboratorPermission::EditDetails)) {
            return Response::deny(__('You are not authorized to publish this addon.'));
        }

        if ($addon->publishingRefused()) {
            return Response::deny($addon->publishingRefusedMessage());
        }

        if (! $addon->mod?->isPublished()) {
            return Response::deny(__('The parent mod must be published before its addons can be published.'));
        }

        return Response::allow();
    }

    /**
     * Determine whether the user can attach addon to its parent mod.
     */
    public function attach(User $user, Addon $addon): Response
    {
        // Must have verified email address
        if (! $user->hasVerifiedEmail()) {
            return Response::deny(__('You must verify your email address.'));
        }

        // Addon must be detached
        if (! $addon->isDetached()) {
            return Response::deny(__('This addon is not detached.'));
        }

        // Addon must have a parent mod
        if (! $addon->mod) {
            return Response::deny(__('This addon does not have a parent mod.'));
        }

        if (! $user->isModOrAdmin() && ! $addon->mod->collaboratorCan($user, CollaboratorPermission::ManageAddons)) {
            return Response::deny(__('You must hold Manage addons on the parent mod, or be a moderator/staff member, to attach this addon.'));
        }

        return Response::allow();
    }

    /**
     * Determine whether the user can detach addon from its parent mod.
     */
    public function detach(User $user, Addon $addon): Response
    {
        // Must have verified email address
        if (! $user->hasVerifiedEmail()) {
            return Response::deny(__('You must verify your email address.'));
        }

        // Addon must not already be detached
        if ($addon->isDetached()) {
            return Response::deny(__('This addon is already detached.'));
        }

        // Addon must have a parent mod
        if (! $addon->mod) {
            return Response::deny(__('This addon does not have a parent mod.'));
        }

        if (! $user->isModOrAdmin() && ! $addon->mod->collaboratorCan($user, CollaboratorPermission::ManageAddons)) {
            return Response::deny(__('You must hold Manage addons on the parent mod, or be a moderator/staff member, to detach this addon.'));
        }

        return Response::allow();
    }

    /**
     * Determine whether the user can endorse the addon.
     */
    public function endorse(User $user, Addon $addon): Response
    {
        if (! $user->hasVerifiedEmail()) {
            return Response::deny(__('You must verify your email address before endorsing an addon.'));
        }

        if ($addon->isCollaborator($user)) {
            return Response::deny(__('You cannot endorse your own addon.'));
        }

        $minAgeDays = config()->integer('endorsements.min_account_age_days', 7);

        if ($user->created_at->isAfter(now()->subDays($minAgeDays))) {
            return Response::deny(__('Your account must be at least :days days old to endorse an addon.', [
                'days' => $minAgeDays,
            ]));
        }

        return Response::allow();
    }

    /**
     * Determine whether the user can react to the addon. Like ModPolicy::react(), it has no account-age gate.
     */
    public function react(User $user, Addon $addon): Response
    {
        if (! $this->view($user, $addon)) {
            return Response::denyAsNotFound();
        }

        if (! $user->hasVerifiedEmail()) {
            return Response::deny(__('You must verify your email address before reacting.'));
        }

        if ($addon->isCollaborator($user)) {
            return Response::deny(__('You cannot react to your own addon.'));
        }

        return Response::allow();
    }

    /**
     * Every member sees the action menu. Each item in it is authorized on its own.
     */
    public function viewActions(User $user, Addon $addon): bool
    {
        return $addon->isCollaborator($user);
    }

    /**
     * Determine whether the user can view the addon's stats: its owner, members holding View stats, and staff
     * administrators. Moderators are deliberately excluded.
     */
    public function viewStats(User $user, Addon $addon): bool
    {
        if (! $user->hasVerifiedEmail()) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        return $addon->collaboratorCan($user, CollaboratorPermission::ViewStats);
    }

    /**
     * Determine whether the user can report an addon.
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

        // The addon's team cannot report their own addon.
        if ($reportable instanceof Addon && $reportable->isCollaborator($user)) {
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
