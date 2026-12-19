<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\CollaboratorPermission;
use App\Models\Addon;
use App\Models\Collaborator;
use App\Models\CollaboratorInvitation;
use App\Models\Mod;
use App\Models\User;

/**
 * Callers pass Collaborator::class first (Gate::forUser($u)->allows('cancel', [Collaborator::class, $invitation])) so
 * this policy resolves whatever the target is.
 */
final class CollaboratorPolicy
{
    public function viewTeam(User $user, Mod|Addon $subject): bool
    {
        if (! $user->hasVerifiedEmail()) {
            return false;
        }

        if ($user->isModOrAdmin()) {
            return true;
        }

        return $subject->isCollaborator($user);
    }

    public function manageTeam(User $user, Mod|Addon $subject): bool
    {
        if (! $user->hasVerifiedEmail()) {
            return false;
        }

        if ($user->isModOrAdmin()) {
            return true;
        }

        if ($subject->owner_id === null) {
            return false;
        }

        return $subject->collaboratorCan($user, CollaboratorPermission::ManageCollaborators);
    }

    public function grant(User $user, Mod|Addon $subject, CollaboratorPermission $permission): bool
    {
        if (! $this->manageTeam($user, $subject) || ! $permission->appliesTo($subject)) {
            return false;
        }

        if ($this->isOwnerOrStaff($user, $subject)) {
            return true;
        }

        return $subject->collaboratorCan($user, $permission);
    }

    public function changePermission(User $user, Collaborator|CollaboratorInvitation $target, CollaboratorPermission $permission, bool $grant): bool
    {
        $subject = $target->authorable;

        if (! $this->grant($user, $subject, $permission) || $target->user_id === $user->id) {
            return false;
        }

        if ($permission === CollaboratorPermission::ManageCollaborators && ! $grant) {
            return $this->isOwnerOrStaff($user, $subject);
        }

        return true;
    }

    public function remove(User $user, Collaborator $target): bool
    {
        $subject = $target->authorable;

        if (! $this->manageTeam($user, $subject) || $target->user_id === $user->id) {
            return false;
        }

        if (! $target->isManager()) {
            return true;
        }

        return $this->isOwnerOrStaff($user, $subject);
    }

    public function cancel(User $user, CollaboratorInvitation $invitation): bool
    {
        return $this->manageTeam($user, $invitation->authorable);
    }

    public function leave(User $user, Collaborator $membership): bool
    {
        return $user->hasVerifiedEmail() && $membership->user_id === $user->id;
    }

    public function respond(User $user, CollaboratorInvitation $invitation): bool
    {
        return $user->hasVerifiedEmail() && $invitation->user_id === $user->id;
    }

    private function isOwnerOrStaff(User $user, Mod|Addon $subject): bool
    {
        if ($user->isModOrAdmin()) {
            return true;
        }

        return $user->id === $subject->owner_id;
    }
}
