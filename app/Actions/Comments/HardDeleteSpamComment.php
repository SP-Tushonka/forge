<?php

declare(strict_types=1);

namespace App\Actions\Comments;

use App\Enums\TrackingEventType;
use App\Facades\Track;
use App\Models\Comment;
use Illuminate\Support\Facades\DB;

final class HardDeleteSpamComment
{
    public function execute(Comment $comment, ?string $reason = null): void
    {
        DB::transaction(function () use ($comment, $reason): void {
            $descendantIds = $comment->chainIds();

            if ($descendantIds !== []) {
                Comment::query()->whereIn('id', $descendantIds)->delete();
            }

            Track::eventSync(
                TrackingEventType::COMMENT_HARD_DELETE,
                $comment,
                isModerationAction: true,
                reason: $reason,
            );

            $comment->delete();
        });
    }
}
