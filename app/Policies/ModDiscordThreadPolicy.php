<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\ModDiscordThreadStatus;
use App\Enums\PublishingBlockKind;
use App\Models\Mod;
use App\Models\ModDiscordThread;
use App\Models\User;

final class ModDiscordThreadPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasVerifiedEmail() && $user->isModOrAdmin();
    }

    public function review(User $user, ModDiscordThread $request): bool
    {
        return $this->viewAny($user);
    }

    /**
     * Owner only: admins and maintainers can manage a mod, but the thread is the owner's call.
     */
    public function request(User $user, Mod $mod): bool
    {
        return $user->hasVerifiedEmail()
            && ! $user->isBanned()
            && $mod->owner_id === $user->id
            && ! $user->isBlockedFromPublishing(PublishingBlockKind::Mod);
    }

    public function withdraw(User $user, ModDiscordThread $request): bool
    {
        if (! in_array($request->status, [ModDiscordThreadStatus::Pending, ModDiscordThreadStatus::Approved], true)) {
            return false;
        }

        return $request->mod->owner_id === $user->id && ! $user->isBlockedFromPublishing(PublishingBlockKind::Mod);
    }
}
