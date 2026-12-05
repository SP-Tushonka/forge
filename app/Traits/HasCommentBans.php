<?php

declare(strict_types=1);

namespace App\Traits;

use App\Models\CommentBan;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * @mixin Model
 */
trait HasCommentBans
{
    /**
     * @return MorphMany<CommentBan, $this>
     */
    public function commentBans(): MorphMany
    {
        return $this->morphMany(CommentBan::class, 'bannable');
    }

    public function isCommentBanned(User $user): bool
    {
        return $this->activeCommentBan($user) instanceof CommentBan;
    }

    public function activeCommentBan(User $user): ?CommentBan
    {
        if ($this->relationLoaded('commentBans')) {
            return $this->commentBans
                ->first(fn (CommentBan $ban): bool => $ban->user_id === $user->id
                    && ($ban->expires_at === null || $ban->expires_at->isFuture()));
        }

        return $this->commentBans()->active()->where('user_id', $user->id)->first();
    }
}
