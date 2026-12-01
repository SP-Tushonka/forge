<?php

declare(strict_types=1);

namespace App\Actions\ModIssues;

use App\Enums\TrackingEventType;
use App\Facades\Track;
use App\Models\ModIssueBan;
use App\Models\User;

final readonly class LiftModIssueBan
{
    public function execute(ModIssueBan $ban, User $actor, ?string $reason): void
    {
        $mod = $ban->mod;
        $bannedUserId = $ban->user_id;

        $ban->delete();

        $isStaff = $actor->isModOrAdmin();

        Track::eventSync(
            TrackingEventType::ISSUE_UNBAN,
            $mod,
            ['banned_user_id' => $bannedUserId],
            isModerationAction: $isStaff,
            reason: $isStaff ? $reason : null,
        );
    }
}
