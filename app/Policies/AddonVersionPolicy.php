<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\CollaboratorPermission;
use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\Scopes\PublishedScope;
use App\Models\User;

final class AddonVersionPolicy
{
    /**
     * Determine whether the user can view any addon versions.
     */
    public function viewAny(?User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can view the addon version.
     */
    public function view(?User $user, AddonVersion $addonVersion): bool
    {
        if ($user?->isModOrAdmin()) {
            return true;
        }

        return ! $addonVersion->disabled
            && (! $addonVersion->isHeld() || $this->addon($addonVersion)->isCollaborator($user));
    }

    /**
     * Determine whether the user can submit the addon version for verification.
     */
    public function submitVerification(User $user, AddonVersion $addonVersion): bool
    {
        // Must have verified email address
        if (! $user->hasVerifiedEmail()) {
            return false;
        }

        if ($user->isModOrAdmin()) {
            return true;
        }

        return $addonVersion->addon->collaboratorCan($user, CollaboratorPermission::ManageVersions);
    }

    /**
     * Determine whether the user can create addon versions.
     */
    public function create(User $user, Addon $addon): bool
    {
        return $addon->collaboratorCan($user, CollaboratorPermission::ManageVersions) && $user->hasMfaEnabled();
    }

    /**
     * Determine whether the user can update the addon version.
     */
    public function update(User $user, AddonVersion $addonVersion): bool
    {
        // Must have verified email address
        if (! $user->hasVerifiedEmail()) {
            return false;
        }

        if ($user->isModOrAdmin()) {
            return true;
        }

        return $addonVersion->addon->collaboratorCan($user, CollaboratorPermission::ManageVersions);
    }

    /**
     * Determine whether the user can delete the addon version.
     */
    public function delete(User $user, AddonVersion $addonVersion): bool
    {
        // Must have verified email address
        if (! $user->hasVerifiedEmail()) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        return $addonVersion->addon->owner_id === $user->id;
    }

    /**
     * Determine whether the user can restore the addon version.
     */
    public function restore(User $user, AddonVersion $addonVersion): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the addon version.
     */
    public function forceDelete(User $user, AddonVersion $addonVersion): bool
    {
        return false;
    }

    /**
     * Determine whether the user can download the addon version.
     */
    public function download(?User $user, AddonVersion $addonVersion): bool
    {
        if ($user?->isModOrAdmin()) {
            return true;
        }

        $addon = $this->addon($addonVersion);

        if ($addon->isCollaborator($user)) {
            return true;
        }

        $addonPublished = $addon->published_at !== null && ! $addon->published_at->isFuture();
        $versionPublished = $addonVersion->published_at !== null && ! $addonVersion->published_at->isFuture();

        return $addonPublished && ! $addon->disabled && $versionPublished && ! $addonVersion->disabled
            && ! $addonVersion->isHeld();
    }

    /**
     * Determine whether the user can disable the model.
     */
    public function disable(User $user, AddonVersion $addonVersion): bool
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
    public function enable(User $user, AddonVersion $addonVersion): bool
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
    public function unpublish(User $user, AddonVersion $addonVersion): bool
    {
        // Must have verified email address
        if (! $user->hasVerifiedEmail()) {
            return false;
        }

        return $addonVersion->addon->collaboratorCan($user, CollaboratorPermission::ManageVersions);
    }

    /**
     * Determine whether the user can publish the model.
     */
    public function publish(User $user, AddonVersion $addonVersion): bool
    {
        // Must have verified email address
        if (! $user->hasVerifiedEmail()) {
            return false;
        }

        return $addonVersion->addon->collaboratorCan($user, CollaboratorPermission::ManageVersions);
    }

    /**
     * The relation hides an unpublished addon from visitors, so it has to be loaded without the scope.
     */
    private function addon(AddonVersion $addonVersion): Addon
    {
        return $addonVersion->addon()->withoutGlobalScope(PublishedScope::class)->firstOrFail();
    }
}
