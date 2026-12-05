<?php

declare(strict_types=1);

namespace App\Observers;

use App\Actions\ModIssues\HandleModIssueComment;
use App\Facades\CachedGate;
use App\Jobs\CheckCommentForSpam;
use App\Jobs\ProcessCommentNotification;
use App\Jobs\TranslateComment;
use App\Models\Comment;
use App\Models\Mod;
use App\Models\ModIssue;
use App\Support\HomepageSectionCache;

final class CommentObserver
{
    /**
     * Handle the Comment "created" event.
     */
    public function created(Comment $comment): void
    {
        $comment->updateRootId();

        if (! $comment->isRoot()) {
            Comment::refreshThreadVisibility((int) $comment->root_id);
        }

        if ($comment->commentable_type === ModIssue::class) {
            resolve(HandleModIssueComment::class)->execute($comment);
        }

        // Only run the Akismet spam check when the integration is enabled. With Akismet off, mark the comment clean
        // inline so it never flickers through the PENDING ribbon state. Skip when a caller has already seeded the
        // status to CLEAN or SPAM (factories, admin tooling) so we do not clobber it. Note: comments created through
        // Eloquent without an explicit spam_status leave the in-memory attribute null (the DB default fills the row
        // only on insert), so a plain isPendingSpamCheck() check is not enough - treat null as pending too.
        if (config()->boolean('akismet.enabled', false)) {
            dispatch(new CheckCommentForSpam($comment));
        } elseif (! $comment->isSpam() && ! $comment->isSpamClean()) {
            $comment->markAsClean(metadata: ['reason' => 'akismet_disabled'], quiet: true);
        }

        // Detect the comment's language and translate it into English when needed.
        if (config()->boolean('comments.translation.enabled', false)) {
            dispatch(new TranslateComment($comment));
        }

        // Dispatch the comment notification job.
        dispatch(new ProcessCommentNotification($comment));

        $this->flushHomepageSections($comment);
    }

    /**
     * Handle the Comment "updated" event.
     */
    public function updated(Comment $comment): void
    {
        $parentChanged = $comment->wasChanged('parent_id');
        $deletionChanged = $comment->wasChanged('deleted_at');
        $spamChanged = $comment->wasChanged('spam_status');

        if ($parentChanged) {
            $comment->updateRootId();
            $comment->updateChildRootIds();
        }

        if ($parentChanged || $deletionChanged) {
            Comment::refreshThreadVisibility((int) ($comment->root_id ?? $comment->id));
        }

        // Clear cached gate permissions for this comment when it's updated
        CachedGate::clearForModel($comment);

        if ($spamChanged || $deletionChanged) {
            $this->flushHomepageSections($comment);
        }
    }

    /**
     * Handle the Comment "deleted" event.
     */
    public function deleted(Comment $comment): void
    {
        // Clear cached gate permissions for this comment when it's deleted
        CachedGate::clearForModel($comment);

        $this->flushHomepageSections($comment);
    }

    /**
     * Handle the Comment "restored" event.
     */
    public function restored(Comment $comment): void
    {
        // Clear cached gate permissions for this comment when it's restored
        CachedGate::clearForModel($comment);

        $this->flushHomepageSections($comment);
    }

    /**
     * Flush the cached homepage comment feed when the comment belongs to a mod.
     */
    private function flushHomepageSections(Comment $comment): void
    {
        if ($comment->commentable_type === Mod::class) {
            HomepageSectionCache::flushComments();
        }
    }
}
