<?php

declare(strict_types=1);

namespace App\Actions\Comments;

use App\Enums\CollaboratorPermission;
use App\Enums\TrackingEventType;
use App\Facades\Track;
use App\Models\Addon;
use App\Models\CommentBan;
use App\Models\Mod;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;

final readonly class BanFromCommenting
{
    /**
     * Banning someone already banned replaces the terms, so there is only ever one row per member per mod or addon.
     */
    public function execute(Mod|Addon $subject, User $target, User $actor, ?string $reason, ?CarbonImmutable $expiresAt): CommentBan
    {
        Gate::forUser($actor)->authorize('ban', [CommentBan::class, $subject, $target]);

        $ban = $subject->commentBans()->updateOrCreate(
            ['user_id' => $target->id],
            ['banned_by' => $actor->id, 'reason' => $reason, 'expires_at' => $expiresAt],
        );

        // The watch toggle sits behind the create gate, so a banned user could not turn notifications off themselves.
        $subject->unsubscribeUser($target);

        $isModeration = $subject->staffModeration($actor, CollaboratorPermission::BanFromComments);

        Track::eventSync(
            TrackingEventType::COMMENTING_BAN,
            $subject,
            ['banned_user_id' => $target->id],
            isModerationAction: $isModeration,
            reason: $isModeration ? $reason : null,
        );

        return $ban;
    }
}
