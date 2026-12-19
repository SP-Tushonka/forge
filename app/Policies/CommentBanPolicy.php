<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\CollaboratorPermission;
use App\Models\Addon;
use App\Models\Mod;
use App\Models\User;

/**
 * Callers pass CommentBan::class first (Gate::forUser($u)->allows('ban', [CommentBan::class, $mod, $target])) so this
 * policy resolves whatever the subject is.
 */
final class CommentBanPolicy
{
    /**
     * Team members and staff can never be banned, so a ban can't be used to silence the team.
     */
    public function ban(User $user, Mod|Addon $subject, User $target): bool
    {
        if (! $this->manage($user, $subject) || $user->id === $target->id) {
            return false;
        }

        return ! $target->isModOrAdmin() && ! $subject->isCollaborator($target);
    }

    public function manage(User $user, Mod|Addon $subject): bool
    {
        if (! $user->hasVerifiedEmail()) {
            return false;
        }

        if ($user->isModOrAdmin()) {
            return true;
        }

        return $subject->collaboratorCan($user, CollaboratorPermission::BanFromComments);
    }
}
