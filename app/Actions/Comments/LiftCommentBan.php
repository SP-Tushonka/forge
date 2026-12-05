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
use Illuminate\Support\Facades\Gate;

final readonly class LiftCommentBan
{
    public function execute(CommentBan $ban, User $actor, ?string $reason): void
    {
        /** @var Mod|Addon $subject */
        $subject = $ban->bannable;

        Gate::forUser($actor)->authorize('manage', [CommentBan::class, $subject]);

        $bannedUserId = $ban->user_id;

        $ban->delete();

        $isModeration = $subject->staffModeration($actor, CollaboratorPermission::BanFromComments);

        Track::eventSync(
            TrackingEventType::COMMENTING_UNBAN,
            $subject,
            ['banned_user_id' => $bannedUserId],
            isModerationAction: $isModeration,
            reason: $isModeration ? $reason : null,
        );
    }
}
