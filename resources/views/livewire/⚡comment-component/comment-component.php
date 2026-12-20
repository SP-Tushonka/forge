<?php

declare(strict_types=1);

use App\Contracts\Commentable;
use App\Contracts\VersionedCommentable;
use App\Enums\EmojiSurface;
use App\Enums\TrackingEventType;
use App\Enums\VersionChange;
use App\Enums\VersionTagColor;
use App\Facades\CachedGate;
use App\Facades\Track;
use App\Jobs\CheckCommentForSpam;
use App\Jobs\TranslateComment;
use App\Livewire\Concerns\RendersMarkdownPreview;
use App\Models\Addon;
use App\Models\Comment;
use App\Models\CommentBan;
use App\Models\CommentVersion;
use App\Models\Mod;
use App\Models\ModIssue;
use App\Models\ModList;
use App\Models\User;
use App\Rules\DoesNotContainLogFile;
use App\Services\ModeratorChatService;
use App\Support\BatchPermissions;
use App\Support\Timezone;
use App\Traits\Livewire\HandlesReactions;
use App\Traits\Livewire\LinksModerationReport;
use App\Traits\Livewire\WarnsResponsibleUser;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;
use Spatie\Honeypot\Http\Livewire\Concerns\HoneypotData;
use Spatie\Honeypot\Http\Livewire\Concerns\UsesSpamProtection;

/**
 * Single component for managing all comment functionality. The comment ban dialog sits outside it, so a ban re-renders
 * it to drop the banned author's "Ban from commenting" items.
 */
new #[On('comment-ban-updated')] class extends Component
{
    use HandlesReactions;
    use LinksModerationReport;
    use RendersMarkdownPreview;
    use UsesSpamProtection;
    use WarnsResponsibleUser;
    use WithPagination;

    /**
     * List of abilities to batch-check for each comment.
     *
     * @var array<int, string>
     */
    protected const array COMMENT_ABILITIES = [
        'seeRibbon',
        'update',
        'delete',
        'viewActions',
        'viewStaffActions',
        'modOwnerSoftDelete',
        'modOwnerRestore',
        'pin',
        'unpin',
        'softDelete',
        'hardDelete',
        'restore',
        'markAsSpam',
        'markAsHam',
        'checkForSpam',
        'showOwnerPinAction',
        'viewVersionHistory',
        'react',
        'banFromIssues',
        'banFromCommenting',
    ];

    /**
     * The commentable model.
     *
     * Must be locked to prevent data leak on disabled mods
     *
     * @var Commentable<Mod|User>
     */
    #[Locked]
    public Commentable $commentable;

    /**
     * The honeypot data to be validated.
     */
    public HoneypotData $honeypotData;

    /**
     * Body for new root comment.
     */
    public string $newCommentBody = '';

    /**
     * Form states for reply and edit forms indexed by comment ID and type.
     *
     * @var array<string, array{body: string, visible: bool}>
     */
    public array $formStates = [];

    /**
     * Descendant flags indexed by comment ID.
     *
     * @var array<int, bool>
     */
    public array $showDescendants = [];

    /**
     * Loaded descendants indexed by comment ID.
     *
     * @var array<int, Collection<int, Comment>>
     */
    public array $loadedDescendants = [];

    /**
     * Descendant counts indexed by comment ID.
     *
     * @var array<int, int>
     */
    public array $descendantCounts = [];

    /**
     * Whether the current user is subscribed to notifications.
     */
    public bool $isSubscribed = false;

    /**
     * Delete modal state properties.
     */
    public bool $showDeleteModal = false;

    public ?int $deletingCommentId = null;

    public string $deleteModalTitle = '';

    public string $deleteModalMessage = '';

    public string $deleteModalAction = '';

    /**
     * Soft delete modal state properties.
     */
    public bool $showSoftDeleteModal = false;

    public ?int $softDeletingCommentId = null;

    /**
     * Mod owner soft delete modal state properties.
     */
    public bool $showModOwnerSoftDeleteModal = false;

    public ?int $modOwnerSoftDeletingCommentId = null;

    /**
     * Mod owner restore modal state properties.
     */
    public bool $showModOwnerRestoreModal = false;

    public ?int $modOwnerRestoringCommentId = null;

    /**
     * Hard delete modal state properties.
     */
    public bool $showHardDeleteModal = false;

    public ?int $hardDeletingCommentId = null;

    public int $hardDeleteDescendantCount = 0;

    // Pin/Unpin modal properties
    public bool $showPinModal = false;

    public bool $showUnpinModal = false;

    public ?int $pinningCommentId = null;

    // Spam action modal properties
    public bool $showMarkAsSpamModal = false;

    public bool $showMarkAsCleanModal = false;

    public bool $showCheckForSpamModal = false;

    public ?int $spamActionCommentId = null;

    public bool $showStaffModeratedModal = false;

    // Restore modal properties
    public bool $showRestoreModal = false;

    public ?int $restoringCommentId = null;

    /**
     * Reason/note for moderation actions.
     */
    public string $moderationReason = '';

    /**
     * The message the comment's author receives from Moderator.
     */
    public string $moderationUserMessage = '';

    /**
     * Spam check tracking state.
     *
     * @var array<int, array{inProgress: bool, startedAt: string|null}>
     */
    #[Locked]
    public array $spamCheckStates = [];

    // Version history modal properties. The ids must stay locked cause openVersionModal() is the only
    // authorized way to set them and the computed getters that read them do a bare find() with no further
    // checks
    public bool $showVersionModal = false;

    #[Locked]
    public ?int $viewingVersionId = null;

    #[Locked]
    public ?int $viewingVersionCommentId = null;

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->honeypotData = new HoneypotData;
        $this->initializeSubscriptionStatus();
        $this->initializeDescendantCounts();
    }

    /**
     * Re-check a disabled commentable on every subsequent request
     */
    public function hydrate(): void
    {
        $commentable = $this->commentable;

        if (($commentable instanceof Mod || $commentable instanceof Addon) && $commentable->disabled) {
            CachedGate::authorize('view', $commentable);
        }

        // An issue can be deleted, or its mod unpublished, while the thread is open
        if ($commentable instanceof ModIssue) {
            CachedGate::authorize('view', $commentable);
        }
    }

    /**
     * Get the total comment count.
     */
    #[Computed]
    public function commentCount(): int
    {
        return $this->commentable->comments()
            ->visibleToUser(Auth::user(), $this->seesDeletedComments)
            ->count();
    }

    /**
     * Whether the viewer moderates this thread, and so still sees its deleted comments and the replies below them.
     */
    #[Computed]
    public function seesDeletedComments(): bool
    {
        // The same load setCommentableRelationOnComments() makes later, so the gate reads it instead of querying
        if (Auth::check() && ($this->commentable instanceof Mod || $this->commentable instanceof Addon)) {
            $this->commentable->loadMissing('memberships.grants');
        }

        return $this->commentable->seesDeletedComments(Auth::user());
    }

    /**
     * The version new comments are stamped with, and that existing stamps are compared against.
     */
    #[Computed]
    public function latestCommentableVersion(): ?string
    {
        return $this->commentable instanceof VersionedCommentable
            ? $this->commentable->getCommentableVersion()
            : null;
    }

    /**
     * The tag colour for a comment stamped with the given version. A comment on the current version is always green;
     * with no public version left to compare against it stays neutral.
     */
    public function commentVersionTagColor(string $version): VersionTagColor
    {
        if ($this->latestCommentableVersion === null || ! $this->commentable instanceof VersionedCommentable) {
            return VersionTagColor::Neutral;
        }

        $change = VersionChange::between($version, $this->latestCommentableVersion);

        return $change instanceof VersionChange ? $this->commentable->getCommentVersionTagColor($change) : VersionTagColor::Green;
    }

    /**
     * Get the IDs of users blocked by the authenticated user.
     *
     * @return list<int>
     */
    #[Computed]
    public function blockedUserIds(): array
    {
        $user = Auth::user();
        if (! $user) {
            return [];
        }

        /** @var list<int> */
        return $user->blocking()->pluck('blocked_id')->all();
    }

    /**
     * Determine if the comment's author is blocked by the authenticated user.
     */
    public function isCommentAuthorBlocked(Comment $comment): bool
    {
        return in_array($comment->user_id, $this->blockedUserIds, true);
    }

    /**
     * Create a new root comment.
     */
    public function createComment(): void
    {
        $this->authorize('create', [Comment::class, $this->commentable]);
        $this->protectAgainstSpam();

        if (! $this->checkRateLimit('newCommentBody')) {
            return;
        }

        $this->validateComment('newCommentBody');
        $comment = $this->storeComment($this->newCommentBody);

        Track::event(TrackingEventType::COMMENT_CREATE, $comment);

        $this->applyRateLimit();

        $this->newCommentBody = '';

        // Clear cached computed properties.
        unset($this->commentCount);

        $this->dispatch('$refresh');
    }

    /**
     * Create a reply to a comment.
     */
    public function createReply(int $parentId): void
    {
        // Validate parent comment exists and belongs to this commentable.
        $parentComment = $this->validateParentComment($parentId);

        $this->authorize('create', [Comment::class, $this->commentable, $parentComment]);
        $this->protectAgainstSpam();

        $formKey = $this->getFormKey('reply', $parentId);
        $fieldKey = sprintf('formStates.%s.body', $formKey);

        if (! $this->checkRateLimit($fieldKey)) {
            return;
        }

        $body = $this->formStates[$formKey]['body'] ?? '';
        $this->validateComment($fieldKey, 'reply');
        $comment = $this->storeComment($body, $parentId);

        Track::event(TrackingEventType::COMMENT_CREATE, $comment);

        $this->applyRateLimit();

        $this->hideForm('reply', $parentId);

        // Update reply counts and clear loaded replies for the parent.
        $rootId = $parentComment->isRoot() ? $parentComment->id : $parentComment->root_id;

        if ($rootId) {
            $this->descendantCounts[$rootId] = ($this->descendantCounts[$rootId] ?? 0) + 1;

            // Clear the loaded descendants to force reload when toggled.
            unset($this->loadedDescendants[$rootId]);

            // Automatically show descendants after creating a new reply.
            $this->showDescendants[$rootId] = true;
            $this->loadDescendants($rootId);
        }

        // Clear cached computed properties.
        unset($this->commentCount);

        $this->dispatch('$refresh');
    }

    /**
     * Update an existing comment.
     */
    public function updateComment(int $commentId): void
    {
        $comment = Comment::query()->findOrFail($commentId);
        $this->validateCommentBelongsToCommentable($comment);
        $comment->setRelation('commentable', $this->commentable);
        $this->authorize('update', $comment);
        $this->protectAgainstSpam();

        $formKey = $this->getFormKey('edit', $comment->id);
        $fieldKey = 'formStates.'.$formKey.'.body';
        $body = $this->formStates[$formKey]['body'] ?? '';

        $this->validateComment($fieldKey);

        // Create new version with updated content
        /** @var int $maxVersion */
        $maxVersion = $comment->versions()->max('version_number') ?? 0;
        $nextVersionNumber = $maxVersion + 1;
        $comment->versions()->create([
            'body' => mb_trim($body),
            'version_number' => $nextVersionNumber,
            'created_at' => now(),
        ]);

        // Preserve the prior spam_status so a clean comment doesn't flicker out of view during the recheck window;
        // the queued job overwrites it once Akismet resolves.
        $comment->edited_at = now();
        $comment->save();

        // Only reset the spam state and queue a recheck when the Akismet integration is enabled. With Akismet off
        // there is nothing to recheck against, so leaving the prior status in place keeps the UI stable.
        if (config()->boolean('akismet.enabled', false)) {
            $comment->resetSpamStateForRecheck();
        }

        // Reload the latestVersion relationship
        $comment->unsetRelation('latestVersion');
        $comment->load('latestVersion');

        if (config()->boolean('akismet.enabled', false)) {
            dispatch(new CheckCommentForSpam($comment));
        }

        // The edit created a new version, so detect its language and translate it again when needed.
        if (config()->boolean('comments.translation.enabled', false)) {
            dispatch(new TranslateComment($comment));
        }

        Track::event(TrackingEventType::COMMENT_EDIT, $comment);

        $this->hideForm('edit', $comment->id);
    }

    /**
     * Show delete confirmation modal.
     */
    public function confirmDeleteComment(int $commentId): void
    {
        $comment = Comment::query()->findOrFail($commentId);
        $this->validateCommentBelongsToCommentable($comment);

        if ($this->refusedByStaffRuling($comment)) {
            return;
        }

        $this->authorize('delete', $comment);

        $this->deletingCommentId = $commentId;
        $this->deleteModalTitle = 'Delete Comment';
        $this->deleteModalMessage = 'Are you sure you want to delete this comment?';
        $this->deleteModalAction = 'delete';
        $this->showDeleteModal = true;
    }

    /**
     * Delete a comment.
     */
    public function deleteComment(Comment|int|null $commentId = null): void
    {
        // Support both direct calls and modal confirmations
        if ($commentId instanceof Comment) {
            $comment = $commentId;
        } else {
            $commentId ??= $this->deletingCommentId;
            if (! $commentId) {
                return;
            }

            $comment = Comment::query()->findOrFail($commentId);
        }

        $this->validateCommentBelongsToCommentable($comment);

        if ($this->refusedByStaffRuling($comment)) {
            return;
        }

        $this->authorize('delete', $comment);

        $editTimeLimit = config('comments.editing.edit_time_limit_minutes', 5);
        $isWithinTimeLimit = $comment->created_at && $comment->created_at->diffInMinutes(now()) <= $editTimeLimit;
        $hasNoChildren = $comment->chainIds() === [];

        if ($isWithinTimeLimit && $hasNoChildren) {
            // Update reply counts if this is a reply being permanently deleted
            if (! $comment->isRoot()) {
                $rootId = $comment->root_id;
                if ($rootId && isset($this->descendantCounts[$rootId])) {
                    $this->descendantCounts[$rootId] = max(0, $this->descendantCounts[$rootId] - 1);
                    // Clear loaded descendants to force reload
                    unset($this->loadedDescendants[$rootId]);
                }
            }

            $comment->delete();
        } else {
            $comment->update(['deleted_at' => now(), 'deleted_by' => Auth::id()]);

            // The author counts as the public, so their own deleted comment's chain drops out of their view too
            $this->initializeDescendantCounts();
            unset($this->loadedDescendants[$comment->root_id ?? $comment->id]);
        }

        Track::event(TrackingEventType::COMMENT_SOFT_DELETE, $comment);

        // Clear cached computed properties.
        unset($this->commentCount);

        $this->showDeleteModal = false;
        $this->deletingCommentId = null;

        $this->dispatch('$refresh');
    }

    /**
     * Show pin confirmation modal.
     */
    public function confirmPinComment(int $commentId): void
    {
        $this->resetModerationReport();
        $this->resetModerationWarning();
        $comment = Comment::query()->findOrFail($commentId);
        $this->validateCommentBelongsToCommentable($comment);

        if ($this->refusedByStaffRuling($comment)) {
            return;
        }

        $this->authorize('pin', $comment);

        $this->pinningCommentId = $commentId;
        $this->showPinModal = true;
    }

    /**
     * Show unpin confirmation modal.
     */
    public function confirmUnpinComment(int $commentId): void
    {
        $this->resetModerationReport();
        $this->resetModerationWarning();
        $comment = Comment::query()->findOrFail($commentId);
        $this->validateCommentBelongsToCommentable($comment);

        if ($this->refusedByStaffRuling($comment)) {
            return;
        }

        $this->authorize('unpin', $comment);

        $this->pinningCommentId = $commentId;
        $this->showUnpinModal = true;
    }

    /**
     * Pin a comment.
     */
    public function pinComment(?int $commentId = null): void
    {
        $commentId ??= $this->pinningCommentId;
        if (! $commentId) {
            return;
        }

        $comment = Comment::query()->findOrFail($commentId);
        $this->validateCommentBelongsToCommentable($comment);

        if ($this->refusedByStaffRuling($comment)) {
            return;
        }

        $this->authorize('pin', $comment);

        abort_if($comment->isDeleted(), 403);

        $this->withModerationReport($this->moderationReason, function () use ($comment): void {
            $comment->update(['pinned_at' => now(), 'pinned_by' => Auth::id()]);
            $this->stampStaffModeration($comment);

            Track::eventSync(
                TrackingEventType::COMMENT_PIN,
                $comment,
                isModerationAction: Auth::user()?->isModOrAdmin() ?? false,
                reason: $this->moderationReason ?: null
            );
        });

        Flux::toast(heading: 'Comment Pinned', text: 'The comment has been successfully pinned.', variant: 'success');
        $this->showPinModal = false;
        $this->pinningCommentId = null;
        $this->moderationReason = '';
        $this->moderationUserMessage = '';
        $this->resetModerationReport();
        $this->resetModerationWarning();
    }

    /**
     * Unpin a comment.
     */
    public function unpinComment(?int $commentId = null): void
    {
        $commentId ??= $this->pinningCommentId;
        if (! $commentId) {
            return;
        }

        $comment = Comment::query()->findOrFail($commentId);
        $this->validateCommentBelongsToCommentable($comment);

        if ($this->refusedByStaffRuling($comment)) {
            return;
        }

        $this->authorize('unpin', $comment);

        $this->withModerationReport($this->moderationReason, function () use ($comment): void {
            $comment->update(['pinned_at' => null, 'pinned_by' => null]);
            $this->stampStaffModeration($comment);

            Track::eventSync(
                TrackingEventType::COMMENT_UNPIN,
                $comment,
                isModerationAction: Auth::user()?->isModOrAdmin() ?? false,
                reason: $this->moderationReason ?: null
            );
        });

        Flux::toast(heading: 'Comment Unpinned', text: 'The comment has been successfully unpinned.', variant: 'success');
        $this->showUnpinModal = false;
        $this->pinningCommentId = null;
        $this->moderationReason = '';
        $this->moderationUserMessage = '';
        $this->resetModerationReport();
        $this->resetModerationWarning();
    }

    /**
     * Show soft delete confirmation modal.
     */
    public function confirmSoftDeleteComment(int $commentId): void
    {
        $this->resetModerationReport();
        $this->resetModerationWarning();
        $comment = Comment::query()->findOrFail($commentId);
        $this->validateCommentBelongsToCommentable($comment);
        $this->authorize('softDelete', $comment);

        $this->softDeletingCommentId = $commentId;
        $this->showSoftDeleteModal = true;
    }

    /**
     * Soft delete a comment.
     */
    public function softDeleteComment(?int $commentId = null): void
    {
        $commentId ??= $this->softDeletingCommentId;
        if (! $commentId) {
            return;
        }

        $comment = Comment::query()->findOrFail($commentId);
        $this->validateCommentBelongsToCommentable($comment);
        $this->authorize('softDelete', $comment);
        $recipients = $this->moderationRecipients($comment);
        $this->validateModeration($recipients);
        $target = $this->moderationWarnTarget($comment, $this->moderationWarn, $this->moderationWarnUserId);

        $this->withModerationReport($this->moderationReason, function () use ($comment, $recipients, $target): void {
            $comment->update(['deleted_at' => now(), 'deleted_by' => Auth::id(), 'staff_moderated_at' => now()]);

            $event = Track::eventSync(
                TrackingEventType::COMMENT_SOFT_DELETE,
                $comment,
                isModerationAction: true,
                reason: $this->moderationReason ?: null
            );

            resolve(ModeratorChatService::class)->postActionEntry($event, $comment, $this->moderationUserMessage, $recipients);

            $this->issueModerationWarning($target, $this->moderationReason, $this->moderationUserMessage);
        });

        $this->updateCachedDescendant($comment);

        // Dispatch event to update the ribbon component.
        $this->dispatch('comment-updated', $commentId, deleted: true);

        $this->showSoftDeleteModal = false;
        $this->softDeletingCommentId = null;
        $this->moderationReason = '';
        $this->moderationUserMessage = '';
        $this->resetModerationReport();
        $this->resetModerationWarning();

        Flux::toast(heading: 'Comment Deleted', text: 'The comment has been successfully deleted.', variant: 'success');
    }

    /**
     * Show mod owner soft delete confirmation modal.
     */
    public function confirmModOwnerSoftDeleteComment(int $commentId): void
    {
        $comment = Comment::query()->findOrFail($commentId);
        $this->validateCommentBelongsToCommentable($comment);

        if ($this->refusedByStaffRuling($comment)) {
            return;
        }

        $this->authorize('modOwnerSoftDelete', $comment);

        $this->modOwnerSoftDeletingCommentId = $commentId;
        $this->showModOwnerSoftDeleteModal = true;
    }

    /**
     * Mod owner soft delete a comment.
     */
    public function modOwnerSoftDeleteComment(?int $commentId = null): void
    {
        $commentId ??= $this->modOwnerSoftDeletingCommentId;
        if (! $commentId) {
            return;
        }

        $comment = Comment::query()->findOrFail($commentId);
        $this->validateCommentBelongsToCommentable($comment);

        if ($this->refusedByStaffRuling($comment)) {
            return;
        }

        $this->authorize('modOwnerSoftDelete', $comment);

        $comment->update(['deleted_at' => now(), 'deleted_by' => Auth::id()]);

        Track::event(TrackingEventType::COMMENT_SOFT_DELETE, $comment);

        $this->updateCachedDescendant($comment);

        // Dispatch event to update the ribbon component.
        $this->dispatch('comment-updated', $commentId, deleted: true);

        $this->showModOwnerSoftDeleteModal = false;
        $this->modOwnerSoftDeletingCommentId = null;

        Flux::toast(heading: 'Comment Deleted', text: 'The comment has been successfully deleted.', variant: 'success');
    }

    /**
     * Show mod owner restore confirmation modal.
     */
    public function confirmModOwnerRestoreComment(int $commentId): void
    {
        $comment = Comment::query()->findOrFail($commentId);
        $this->validateCommentBelongsToCommentable($comment);

        if ($this->refusedByStaffRuling($comment)) {
            return;
        }

        $this->authorize('modOwnerRestore', $comment);

        $this->modOwnerRestoringCommentId = $commentId;
        $this->showModOwnerRestoreModal = true;
    }

    /**
     * Mod owner restore a comment.
     */
    public function modOwnerRestoreComment(?int $commentId = null): void
    {
        $commentId ??= $this->modOwnerRestoringCommentId;
        if (! $commentId) {
            return;
        }

        $comment = Comment::query()->findOrFail($commentId);
        $this->validateCommentBelongsToCommentable($comment);

        if ($this->refusedByStaffRuling($comment)) {
            return;
        }

        $this->authorize('modOwnerRestore', $comment);

        $comment->update(['deleted_at' => null, 'deleted_by' => null]);

        Track::event(TrackingEventType::COMMENT_RESTORE, $comment);

        $this->updateCachedDescendant($comment);

        // Dispatch event to update the ribbon component.
        $this->dispatch('comment-updated', $commentId, deleted: false);

        $this->showModOwnerRestoreModal = false;
        $this->modOwnerRestoringCommentId = null;

        Flux::toast(heading: 'Comment Restored', text: 'The comment has been successfully restored.', variant: 'success');
    }

    /**
     * Show restore confirmation modal.
     */
    public function confirmRestoreComment(int $commentId): void
    {
        $this->resetModerationReport();
        $this->resetModerationWarning();
        $comment = Comment::query()->findOrFail($commentId);
        $this->validateCommentBelongsToCommentable($comment);
        $this->authorize('restore', $comment);

        $this->restoringCommentId = $commentId;
        $this->showRestoreModal = true;
    }

    /**
     * Restore a deleted comment.
     */
    public function restoreComment(?int $commentId = null): void
    {
        $commentId ??= $this->restoringCommentId;
        if (! $commentId) {
            return;
        }

        $comment = Comment::query()->findOrFail($commentId);
        $this->validateCommentBelongsToCommentable($comment);
        $this->authorize('restore', $comment);
        $recipients = $this->moderationRecipients($comment);
        $this->validateModeration($recipients);

        $this->withModerationReport($this->moderationReason, function () use ($comment, $recipients): void {
            $comment->update(['deleted_at' => null, 'deleted_by' => null, 'staff_moderated_at' => now()]);

            $event = Track::eventSync(
                TrackingEventType::COMMENT_RESTORE,
                $comment,
                isModerationAction: true,
                reason: $this->moderationReason ?: null
            );

            resolve(ModeratorChatService::class)->postActionEntry($event, $comment, $this->moderationUserMessage, $recipients);
        });

        $this->updateCachedDescendant($comment);

        // Dispatch event to update the ribbon component.
        $this->dispatch('comment-updated', $commentId, deleted: false);

        $this->showRestoreModal = false;
        $this->restoringCommentId = null;
        $this->moderationReason = '';
        $this->moderationUserMessage = '';
        $this->resetModerationReport();
        $this->resetModerationWarning();

        Flux::toast(heading: 'Comment Restored', text: 'The comment has been successfully restored.', variant: 'success');
    }

    /**
     * Show mark as spam confirmation modal.
     */
    public function confirmMarkAsSpam(int $commentId): void
    {
        $this->resetModerationReport();
        $this->resetModerationWarning();
        $comment = Comment::query()->findOrFail($commentId);
        $this->validateCommentBelongsToCommentable($comment);
        $this->authorize('markAsSpam', $comment);

        $this->spamActionCommentId = $commentId;
        $this->showMarkAsSpamModal = true;
    }

    /**
     * Show mark as clean confirmation modal.
     */
    public function confirmMarkAsClean(int $commentId): void
    {
        $this->resetModerationReport();
        $this->resetModerationWarning();
        $comment = Comment::query()->findOrFail($commentId);
        $this->validateCommentBelongsToCommentable($comment);
        $this->authorize('markAsHam', $comment);

        $this->spamActionCommentId = $commentId;
        $this->showMarkAsCleanModal = true;
    }

    /**
     * Mark a comment as spam.
     */
    public function markCommentAsSpam(?int $commentId = null): void
    {
        $commentId ??= $this->spamActionCommentId;
        if (! $commentId) {
            return;
        }

        $comment = Comment::query()->findOrFail($commentId);
        $this->validateCommentBelongsToCommentable($comment);
        $this->authorize('markAsSpam', $comment);
        $recipients = $this->moderationRecipients($comment);
        $this->validateModeration($recipients);
        $target = $this->moderationWarnTarget($comment, $this->moderationWarn, $this->moderationWarnUserId);

        $this->withModerationReport($this->moderationReason, function () use ($comment, $recipients, $target): void {
            $comment->markAsSpamByModerator((int) auth()->id());
            $this->stampStaffModeration($comment);

            $event = Track::eventSync(
                TrackingEventType::COMMENT_MARK_SPAM,
                $comment,
                isModerationAction: true,
                reason: $this->moderationReason ?: null
            );

            resolve(ModeratorChatService::class)->postActionEntry($event, $comment, $this->moderationUserMessage, $recipients);

            $this->issueModerationWarning($target, $this->moderationReason, $this->moderationUserMessage);
        });

        $this->updateCachedDescendant($comment);

        // Dispatch event to update the ribbon component.
        $this->dispatch('comment-updated', $commentId, spam: true);

        Flux::toast(heading: 'Marked as Spam', text: 'The comment has been marked as spam.', variant: 'success');
        $this->showMarkAsSpamModal = false;
        $this->spamActionCommentId = null;
        $this->moderationReason = '';
        $this->moderationUserMessage = '';
        $this->resetModerationReport();
        $this->resetModerationWarning();
    }

    /**
     * Mark a comment as clean (not spam).
     */
    public function markCommentAsHam(?int $commentId = null): void
    {
        $commentId ??= $this->spamActionCommentId;
        if (! $commentId) {
            return;
        }

        $comment = Comment::query()->findOrFail($commentId);
        $this->validateCommentBelongsToCommentable($comment);
        $this->authorize('markAsHam', $comment);

        $this->withModerationReport($this->moderationReason, function () use ($comment): void {
            $comment->markAsHam();
            $this->stampStaffModeration($comment);

            Track::eventSync(
                TrackingEventType::COMMENT_MARK_CLEAN,
                $comment,
                isModerationAction: true,
                reason: $this->moderationReason ?: null
            );
        });

        $this->updateCachedDescendant($comment);

        // Dispatch event to update the ribbon component.
        $this->dispatch('comment-updated', $commentId, spam: false);

        Flux::toast(heading: 'Marked as Clean', text: 'The comment has been marked as clean.', variant: 'success');
        $this->showMarkAsCleanModal = false;
        $this->spamActionCommentId = null;
        $this->moderationReason = '';
        $this->moderationUserMessage = '';
        $this->resetModerationReport();
        $this->resetModerationWarning();
    }

    /**
     * Show check for spam confirmation modal.
     */
    public function confirmCheckForSpam(int $commentId): void
    {
        $comment = Comment::query()->findOrFail($commentId);
        $this->validateCommentBelongsToCommentable($comment);
        $this->authorize('checkForSpam', $comment);

        $this->spamActionCommentId = $commentId;
        $this->showCheckForSpamModal = true;
    }

    /**
     * Check a comment for spam.
     */
    public function checkCommentForSpam(?int $commentId = null): void
    {
        $commentId ??= $this->spamActionCommentId;
        if (! $commentId) {
            return;
        }

        $comment = Comment::query()->findOrFail($commentId);
        $this->validateCommentBelongsToCommentable($comment);
        $this->authorize('checkForSpam', $comment);

        // Store the current spam check timestamp for polling.
        $this->spamCheckStates[$commentId] = [
            'inProgress' => true,
            'startedAt' => $comment->spam_checked_at?->toISOString(),
        ];

        dispatch(new CheckCommentForSpam($comment, isRecheck: true));

        // Start polling for results
        $this->dispatch('start-spam-check-polling', $commentId);

        $this->showCheckForSpamModal = false;
        $this->spamActionCommentId = null;

        Flux::toast(heading: 'Spam Check', text: 'Checking comment for spam...');
    }

    /**
     * Poll for spam check completion.
     */
    public function pollSpamCheckStatus(int $commentId): void
    {
        if (! isset($this->spamCheckStates[$commentId]) || ! $this->spamCheckStates[$commentId]['inProgress']) {
            return;
        }

        $comment = Comment::query()->find($commentId);
        if (! $comment) {
            return;
        }

        $this->validateCommentBelongsToCommentable($comment);
        $this->authorize('checkForSpam', $comment);

        // Check if the spam check has completed (timestamp changed)
        $newSpamCheckedAt = $comment->spam_checked_at?->toISOString();
        $startedAt = $this->spamCheckStates[$commentId]['startedAt'];
        $timestampChanged = $newSpamCheckedAt !== $startedAt;

        if ($timestampChanged) {
            $this->spamCheckStates[$commentId]['inProgress'] = false;

            // Dispatch events to refresh the ribbon.
            $this->dispatch('comment-updated', $commentId, spam: $comment->isSpam());

            // Stop polling.
            $this->dispatch('stop-spam-check-polling', $commentId);

            // Show the result message based on spam status and metadata.
            if ($comment->isSpam()) {
                Flux::toast(heading: 'Spam Detected', text: 'The comment has been identified as spam.', variant: 'warning');
            } elseif ($comment->spam_metadata && isset($comment->spam_metadata['error'])) {
                /** @var string $errorMessage */
                $errorMessage = $comment->spam_metadata['error_message'] ?? 'API error';
                Flux::toast(heading: 'Spam Check Failed', text: 'Spam check failed: '.$errorMessage, variant: 'danger');
            } else {
                Flux::toast(heading: 'Comment Clean', text: 'The comment has been verified as clean.', variant: 'success');
            }
        }
    }

    /**
     * Show hard-delete confirmation modal.
     */
    public function confirmHardDeleteComment(int $commentId): void
    {
        $this->resetModerationReport();
        $this->resetModerationWarning();
        $comment = Comment::query()->findOrFail($commentId);
        $this->validateCommentBelongsToCommentable($comment);
        $this->authorize('hardDelete', $comment);

        $this->hardDeletingCommentId = $commentId;
        $this->hardDeleteDescendantCount = count($comment->chainIds());
        $this->showHardDeleteModal = true;
    }

    /**
     * Hard-delete a comment and its descendants.
     */
    public function hardDeleteComment(?int $commentId = null): void
    {
        $commentId ??= $this->hardDeletingCommentId;
        if (! $commentId) {
            return;
        }

        $comment = Comment::query()->findOrFail($commentId);
        $this->validateCommentBelongsToCommentable($comment);
        $this->authorize('hardDelete', $comment);
        $recipients = $this->moderationRecipients($comment);
        $this->validateModeration($recipients);
        $target = $this->moderationWarnTarget($comment, $this->moderationWarn, $this->moderationWarnUserId);

        $this->withModerationReport($this->moderationReason, function () use ($comment, $recipients, $target): void {
            Comment::query()->whereIn('id', $comment->chainIds())->delete();
            $comment->delete();

            $event = Track::eventSync(
                TrackingEventType::COMMENT_HARD_DELETE,
                $comment,
                isModerationAction: true,
                reason: $this->moderationReason ?: null
            );

            resolve(ModeratorChatService::class)->postActionEntry($event, $comment, $this->moderationUserMessage, $recipients);

            $this->issueModerationWarning($target, $this->moderationReason, $this->moderationUserMessage);
        });

        $this->initializeDescendantCounts();
        unset($this->loadedDescendants[$comment->root_id ?? $comment->id]);
        unset($this->commentCount);

        $this->showHardDeleteModal = false;
        $this->hardDeletingCommentId = null;
        $this->hardDeleteDescendantCount = 0;
        $this->moderationReason = '';
        $this->moderationUserMessage = '';
        $this->resetModerationReport();
        $this->resetModerationWarning();

        Flux::toast(heading: 'Thread Deleted', text: 'The comment thread has been permanently deleted.', variant: 'success');
    }

    /**
     * Show version history modal for a specific version.
     */
    public function openVersionModal(int $commentId, int $versionId): void
    {
        $comment = Comment::query()->findOrFail($commentId);
        $this->validateCommentBelongsToCommentable($comment);
        $this->authorize('viewVersionHistory', $comment);

        $version = CommentVersion::query()->where('comment_id', $comment->id)->find($versionId);
        abort_unless($version instanceof CommentVersion, 404);

        $this->viewingVersionId = $version->id;
        $this->viewingVersionCommentId = $comment->id;
        $this->showVersionModal = true;
    }

    /**
     * Get the version being viewed in the modal.
     */
    #[Computed]
    public function viewingVersion(): ?CommentVersion
    {
        if (! $this->viewingVersionId) {
            return null;
        }

        return CommentVersion::query()
            ->where('comment_id', $this->viewingVersionCommentId)
            ->find($this->viewingVersionId);
    }

    /**
     * Get the comment for the version being viewed in the modal.
     */
    #[Computed]
    public function viewingVersionComment(): ?Comment
    {
        if (! $this->viewingVersionCommentId) {
            return null;
        }

        return Comment::with('user')->find($this->viewingVersionCommentId);
    }

    /**
     * The comment the open staff moderation modal acts on, whose reports the picker lists first.
     * Each modal reads its own id, and stale ids from cancelled modals are ignored.
     */
    #[Computed]
    public function moderatedComment(): ?Comment
    {
        $id = match (true) {
            $this->showSoftDeleteModal => $this->softDeletingCommentId,
            $this->showHardDeleteModal => $this->hardDeletingCommentId,
            $this->showRestoreModal => $this->restoringCommentId,
            $this->showMarkAsSpamModal, $this->showMarkAsCleanModal, $this->showCheckForSpamModal => $this->spamActionCommentId,
            $this->showPinModal, $this->showUnpinModal => $this->pinningCommentId,
            default => null,
        };

        return $id === null ? null : Comment::query()->find($id);
    }

    /**
     * Toggle subscription to comment notifications for this commentable.
     */
    public function toggleSubscription(): void
    {
        if (! Auth::check()) {
            return;
        }

        /** @var User $user */
        $user = Auth::user();

        if ($this->isSubscribed) {
            $this->commentable->unsubscribeUser($user);
            $this->isSubscribed = false;
        } else {
            $this->commentable->subscribeUser($user);
            $this->isSubscribed = true;
        }
    }

    /**
     * Toggle a reply form for a comment.
     */
    public function toggleReplyForm(int $commentId): void
    {
        $this->toggleForm('reply', $commentId);
    }

    /**
     * Toggle an edit form for a comment.
     */
    public function toggleEditForm(Comment $comment): void
    {
        $this->validateCommentBelongsToCommentable($comment);
        $comment->setRelation('commentable', $this->commentable);
        $this->authorize('update', $comment);

        $this->toggleForm('edit', $comment->id, $comment->body);
    }

    /**
     * Toggle descendants visibility for a comment.
     */
    public function toggleDescendants(int $commentId): void
    {
        $this->showDescendants[$commentId] = ! ($this->showDescendants[$commentId] ?? false);

        // Load descendants if showing and not already loaded.
        if ($this->showDescendants[$commentId] && ! isset($this->loadedDescendants[$commentId])) {
            $this->loadDescendants($commentId);
        }
    }

    /**
     * Load descendants for a specific root comment.
     */
    public function loadDescendants(int $commentId): void
    {
        $comment = Comment::query()->find($commentId);
        if (
            ! $comment ||
            $comment->commentable_id !== $this->getCommentableId() ||
            $comment->commentable_type !== $this->commentable::class
        ) {
            return;
        }

        /** @var Collection<int, Comment> $descendants */
        $descendants = $this->commentable->loadDescendants($comment);

        $this->loadedDescendants[$commentId] = $descendants;
    }

    /**
     * Get the hash ID for a comment without loading the commentable.
     */
    public function getCommentHashId(int $commentId): string
    {
        $tabHash = $this->commentable->getCommentTabHash();

        return $tabHash ? $tabHash.'-comment-'.$commentId : 'comment-'.$commentId;
    }

    /**
     * Check if a comment has visible descendants for the current user.
     */
    public function hasVisibleDescendants(Comment $comment): bool
    {
        // Use the reply count from the cache first.
        if (isset($this->descendantCounts[$comment->id])) {
            return $this->descendantCounts[$comment->id] > 0;
        }

        return $comment->descendants()
            ->visibleToUser(Auth::user(), $this->seesDeletedComments)
            ->exists();
    }

    /**
     * Get descendant count for a comment.
     */
    public function getDescendantCount(int $commentId): int
    {
        return $this->descendantCounts[$commentId] ?? 0;
    }

    /**
     * Check if a form is visible.
     */
    public function isFormVisible(string $type, int $commentId): bool
    {
        $key = $this->getFormKey($type, $commentId);

        return $this->formStates[$key]['visible'] ?? false;
    }

    /**
     * Get form body content.
     */
    public function getFormBody(string $type, int $commentId): string
    {
        $key = $this->getFormKey($type, $commentId);

        return $this->formStates[$key]['body'] ?? '';
    }

    /**
     * Handle a deep link to a specific comment.
     */
    public function handleDeepLink(int $commentId): void
    {
        $comment = Comment::query()->find($commentId);
        if (
            ! $comment ||
            $comment->commentable_id !== $this->getCommentableId() ||
            $comment->commentable_type !== $this->commentable::class
        ) {
            return;
        }

        if ($comment->isHiddenFromPublic() && ! $this->seesDeletedComments) {
            return;
        }

        // Jump to the page that contains the target's root comment so it is actually rendered.
        $rootId = $comment->root_id ?? $comment->id;
        $rootIds = $this->commentable->rootComments()
            ->visibleToUser(Auth::user(), $this->seesDeletedComments)
            ->pluck('comments.id')
            ->all();

        $position = array_search($rootId, $rootIds, true);
        if (is_int($position)) {
            $targetPage = intdiv($position, 10) + 1;
            $currentRaw = $this->getPage('commentPage');
            $currentPage = is_numeric($currentRaw) ? (int) $currentRaw : 1;
            if ($currentPage !== $targetPage) {
                $this->setPage($targetPage, 'commentPage');
            }
        }

        // If it's a descendant comment, we need to load its root's descendants.
        if ($comment->root_id) {
            $this->showDescendants[$comment->root_id] = true;
            $this->loadDescendants($comment->root_id);
        }

        // Dispatch event to scroll to the comment after render. This is caught with AlpineJS.
        $this->dispatch('scroll-to-comment', anchorId: $this->getCommentHashId($commentId));
    }

    /**
     * Get view data.
     *
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $user = Auth::user();

        // Select the root comments based on the user using the visibility scope.
        $rootComments = $this->commentable->rootComments()
            ->visibleToUser($user, $this->seesDeletedComments)
            ->paginate(perPage: 10, pageName: 'commentPage');

        /** @var Collection<int, Comment> $visibleRootComments */
        $visibleRootComments = $rootComments->getCollection();

        // Auto-expand and load descendants for root comments on the current page that have replies.
        // This ensures replies are shown by default, but only for the visible page (not all comments).
        foreach ($visibleRootComments as $rootComment) {
            $commentId = $rootComment->id;
            $hasDescendants = ($this->descendantCounts[$commentId] ?? 0) > 0;

            if ($hasDescendants && ! isset($this->loadedDescendants[$commentId])) {
                $this->showDescendants[$commentId] = true;
                $this->loadDescendants($commentId);
            }
        }

        // Batch compute permissions for all visible comments (root + descendants)
        $permissions = $this->computePermissionsForVisibleComments($visibleRootComments);

        $this->renderedReactableIds = $this->collectRenderedCommentIds($visibleRootComments);
        unset($this->reactionSummary);

        return [
            'rootComments' => $rootComments,
            'visibleRootComments' => $visibleRootComments,
            'permissions' => $permissions,
            'showDescendants' => $this->showDescendants,
            'loadedDescendants' => $this->loadedDescendants,
        ];
    }

    /**
     * Whether the signed-in user is commenting on their own content (or is staff), so update-request warnings do not apply.
     */
    #[Computed]
    public function trustedCommenter(): bool
    {
        $user = Auth::user();

        return $user !== null && $this->isExemptFromRateLimit($user);
    }

    /**
     * Shown in place of the comment box to a viewer banned from commenting on this mod or addon; null otherwise.
     */
    #[Computed]
    public function commentBanNotice(): ?string
    {
        $user = Auth::user();
        $commentable = $this->commentable;

        if (! $user instanceof User || (! $commentable instanceof Mod && ! $commentable instanceof Addon)) {
            return null;
        }

        $ban = $commentable->loadMissing('commentBans')->activeCommentBan($user);

        if (! $ban instanceof CommentBan) {
            return null;
        }

        $notice = $commentable instanceof Addon
            ? __("You can't comment on this addon.")
            : __("You can't comment on this mod.");

        if ($ban->expires_at === null) {
            return $notice;
        }

        return $notice.' '.__('Your ban ends on :date.', [
            'date' => $ban->expires_at->setTimezone(Timezone::resolve($user->timezone))->toFormattedDayDateString(),
        ]);
    }

    /**
     * @return class-string<Comment>
     */
    protected function reactableClass(): string
    {
        return Comment::class;
    }

    /**
     * The bar beneath a comment, which staff restrict separately from writing :shortcode: in the comment itself.
     */
    protected function reactionSurface(): EmojiSurface
    {
        return EmojiSurface::CommentReactions;
    }

    /**
     * Confirm a reaction target really belongs to the commentable this component is rendering. Without it the shared
     * trait would accept any comment id on the site.
     */
    protected function guardReactable(Model $reactable): void
    {
        if ($reactable instanceof Comment) {
            $this->validateCommentBelongsToCommentable($reactable);
        }
    }

    protected function afterReactionToggled(Model $reactable): void
    {
        if (! $reactable instanceof Comment) {
            return;
        }

        $reactable->loadCount('reactions');
        $this->updateCachedDescendant($reactable);

        unset($this->reactionSummary);
    }

    /**
     * Every comment id on screen: the paginated roots plus any descendants already loaded for them.
     *
     * @param  Collection<int, Comment>  $rootComments
     * @return list<int>
     */
    protected function collectRenderedCommentIds(Collection $rootComments): array
    {
        $ids = [];

        foreach ($rootComments as $rootComment) {
            $ids[] = $rootComment->id;

            foreach ($this->loadedDescendants[$rootComment->id] ?? [] as $descendant) {
                $ids[] = $descendant->id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Compute permissions for all visible comments in batch.
     *
     * @param  Collection<int, Comment>  $rootComments
     */
    protected function computePermissionsForVisibleComments(Collection $rootComments): BatchPermissions
    {
        // Collect all comments: root + all loaded descendants
        $allComments = [];

        foreach ($rootComments as $rootComment) {
            $allComments[] = $rootComment;

            // Add loaded descendants if they exist
            $descendants = $this->loadedDescendants[$rootComment->id] ?? null;
            if ($descendants !== null) {
                foreach ($descendants as $descendant) {
                    $allComments[] = $descendant;
                }
            }
        }

        // Set the commentable relation on all comments to prevent N+1 in policies.
        // The policy accesses $comment->commentable which would trigger a query for each comment.
        // Since we already have the commentable model, we can set the relation directly.
        $this->setCommentableRelationOnComments($allComments);

        // Batch compute permissions using CachedGate
        $permissionsArray = CachedGate::batchCheckMultiple(self::COMMENT_ABILITIES, $allComments);

        return new BatchPermissions($permissionsArray);
    }

    /**
     * Set the commentable relation on all comments to prevent N+1 queries in policies.
     *
     * @param  array<Comment>  $comments
     */
    protected function setCommentableRelationOnComments(array $comments): void
    {
        $commentable = $this->commentable;

        // Comment policies check the team's permissions and, for signed-in viewers, the subject's comment bans for every comment
        if ($commentable instanceof Mod || $commentable instanceof Addon) {
            $commentable->loadMissing(Auth::check() ? ['memberships.grants', 'commentBans'] : ['memberships.grants']);
        }

        if ($commentable instanceof ModIssue) {
            $commentable->loadMissing(['mod.owner', 'mod.memberships.grants']);
        }

        // Set the commentable relation on each comment
        foreach ($comments as $comment) {
            $comment->setRelation('commentable', $commentable);
        }
    }

    /**
     * Initialize subscription status.
     */
    protected function initializeSubscriptionStatus(): void
    {
        if (Auth::check()) {
            /** @var User $user */
            $user = Auth::user();
            $this->isSubscribed = $this->commentable->isUserSubscribed($user);
        }
    }

    /**
     * Initialize descendant counts for root comments.
     */
    protected function initializeDescendantCounts(): void
    {
        $this->descendantCounts = $this->commentable->getDescendantCounts();
    }

    /**
     * Check the rate limit for comment creation.
     */
    protected function checkRateLimit(string $errorKey): bool
    {
        /** @var User $user */
        $user = Auth::user();

        if ($this->isExemptFromRateLimit($user)) {
            return true;
        }

        $key = 'comment-creation:'.Auth::id();
        /** @var int $maxAttempts */
        $maxAttempts = config('comments.rate_limiting.max_attempts', 1);

        if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            $seconds = RateLimiter::availableIn($key);
            $this->addError($errorKey, sprintf('Too many comment attempts. Please wait %d seconds before commenting again.', $seconds));

            return false;
        }

        return true;
    }

    /**
     * Apply the rate limit after successful comment creation.
     */
    protected function applyRateLimit(): void
    {
        /** @var User $user */
        $user = Auth::user();

        if (! $this->isExemptFromRateLimit($user)) {
            $key = 'comment-creation:'.Auth::id();
            /** @var int $rateLimitDuration */
            $rateLimitDuration = config('comments.rate_limiting.duration_seconds', 30);
            RateLimiter::hit($key, $rateLimitDuration);
        }
    }

    /**
     * Staff, and owners or collaborators commenting on their own content, are not rate limited.
     */
    protected function isExemptFromRateLimit(User $user): bool
    {
        if ($user->isModOrAdmin()) {
            return true;
        }

        $commentable = $this->commentable;

        return match (true) {
            $commentable instanceof Mod, $commentable instanceof Addon => $commentable->isCollaborator($user),
            $commentable instanceof ModIssue => $commentable->mod->isCollaborator($user),
            $commentable instanceof ModList => $commentable->owner_id === $user->id,
            $commentable instanceof User => $commentable->id === $user->id,
            default => false,
        };
    }

    /**
     * Validate comment input.
     */
    protected function validateComment(string $fieldKey, string $fieldName = 'comment'): void
    {
        /** @var int $minLength */
        $minLength = config('comments.validation.min_length', 3);
        /** @var int $maxLength */
        $maxLength = config('comments.validation.max_length', 10000);

        // Get the raw value and trim it before validation
        /** @var string $rawValue */
        $rawValue = data_get($this, $fieldKey, '');
        $trimmedValue = Str::of($rawValue)->trim()->value();
        data_set($this, $fieldKey, $trimmedValue);

        $this->validate([
            $fieldKey => [
                'required',
                'string',
                sprintf('min:%s', $minLength),
                sprintf('max:%s', $maxLength),
                new DoesNotContainLogFile,
            ],
        ], [], [
            $fieldKey => $fieldName,
        ]);
    }

    /**
     * Validate parent comment exists and belongs to this commentable.
     */
    protected function validateParentComment(int $parentId): Comment
    {
        $parentComment = Comment::query()
            ->with('user')
            ->where('id', $parentId)
            ->where('commentable_id', $this->getCommentableId())
            ->where('commentable_type', $this->commentable::class)
            ->first();

        abort_unless($parentComment !== null, 404, 'Parent comment not found');

        return $parentComment;
    }

    /**
     * Refuse a non-staff action on a comment staff have already ruled on.
     */
    protected function refusedByStaffRuling(Comment $comment): bool
    {
        if (Auth::user()?->isModOrAdmin() || ! $comment->isStaffModerated()) {
            return false;
        }

        $this->closeModerationModals();
        $this->showStaffModeratedModal = true;

        return true;
    }

    /**
     * Close the confirmation modals and clear their pending target.
     */
    protected function closeModerationModals(): void
    {
        $this->showDeleteModal = false;
        $this->showModOwnerSoftDeleteModal = false;
        $this->showModOwnerRestoreModal = false;
        $this->showPinModal = false;
        $this->showUnpinModal = false;

        $this->deletingCommentId = null;
        $this->modOwnerSoftDeletingCommentId = null;
        $this->modOwnerRestoringCommentId = null;
        $this->pinningCommentId = null;
        $this->moderationReason = '';
        $this->moderationUserMessage = '';
        $this->resetModerationReport();
        $this->resetModerationWarning();
    }

    /**
     * The comment's author is told about a staff action in their Moderator chat, unless the comment is the actor's own.
     *
     * @return SupportCollection<int, User>
     */
    protected function moderationRecipients(Comment $comment): SupportCollection
    {
        return resolve(ModeratorChatService::class)->recipientsFor($comment)
            ->reject(fn (User $recipient): bool => $recipient->is(Auth::user()))
            ->values();
    }

    /**
     * Whether the staff modal for this comment asks for a User Message.
     */
    protected function showModerationUserMessage(?int $commentId): bool
    {
        $comment = $commentId === null ? null : Comment::query()->find($commentId);

        return $comment instanceof Comment && $this->moderationRecipients($comment)->isNotEmpty();
    }

    /**
     * @param  SupportCollection<int, User>  $recipients
     */
    protected function validateModeration(SupportCollection $recipients): void
    {
        $this->validate(array_filter([
            'moderationReason' => 'required|string|max:1000',
            'moderationUserMessage' => $recipients->isNotEmpty() ? 'required|string|max:1000' : null,
        ]));
    }

    /**
     * Record that staff have ruled on this comment, for actions content owners can also perform
     */
    protected function stampStaffModeration(Comment $comment): void
    {
        if (Auth::user()?->isModOrAdmin()) {
            $comment->update(['staff_moderated_at' => now()]);
        }
    }

    /**
     * Validate comment belongs to this commentable.
     */
    protected function validateCommentBelongsToCommentable(Comment $comment): void
    {
        abort_if(
            $comment->commentable_id !== $this->getCommentableId() ||
            $comment->commentable_type !== $this->commentable::class,
            403,
            'Cannot perform action on comment from different page'
        );
    }

    /**
     * Store a new comment.
     */
    protected function storeComment(string $body, ?int $parentId = null): Comment
    {
        $comment = $this->commentable->comments()->create([
            'user_id' => Auth::id(),
            'parent_id' => $parentId,
            'commentable_version' => $this->latestCommentableVersion,
            'user_ip' => request()->ip() ?? '',
            'user_agent' => request()->userAgent() ?? '',
            'referrer' => request()->header('referer') ?? '',
        ]);

        // Create initial version with the body content
        $comment->versions()->create([
            'body' => mb_trim($body),
            'version_number' => 1,
            'created_at' => now(),
        ]);

        // Load the version for immediate display
        $comment->load('latestVersion');

        // Load parent relationship for replies to ensure it's available when rendering
        if ($parentId) {
            $comment->load([
                'parent:id,user_id',
                'parent.user:id,name,user_role_id',
                'parent.user.role:id,name,color_class,icon',
            ]);
        }

        return $comment;
    }

    /**
     * Get a form key for state management.
     */
    protected function getFormKey(string $type, int $commentId): string
    {
        return sprintf('%s-%d', $type, $commentId);
    }

    /**
     * Toggle form visibility.
     */
    protected function toggleForm(string $type, int $commentId, ?string $initialBody = null): void
    {
        $key = $this->getFormKey($type, $commentId);

        // Close another form type for the same comment
        $otherType = $type === 'reply' ? 'edit' : 'reply';
        $otherKey = $this->getFormKey($otherType, $commentId);
        unset($this->formStates[$otherKey]);

        if (! isset($this->formStates[$key]['visible'])) {
            $this->formStates[$key] = [
                'visible' => true,
                'body' => $initialBody ?? '',
            ];
        } else {
            $this->formStates[$key]['visible'] = ! $this->formStates[$key]['visible'];
            if ($this->formStates[$key]['visible'] && $initialBody !== null) {
                $this->formStates[$key]['body'] = $initialBody;
            }
        }
    }

    /**
     * Hide a form.
     */
    protected function hideForm(string $type, int $commentId): void
    {
        $key = $this->getFormKey($type, $commentId);
        unset($this->formStates[$key]);
    }

    /**
     * Update a descendant comment in the loaded descendants cache.
     */
    protected function updateCachedDescendant(Comment $comment): void
    {
        // Only process descendant comments.
        if ($comment->isRoot()) {
            return;
        }

        $rootId = $comment->root_id;
        if (! $rootId || ! isset($this->loadedDescendants[$rootId])) {
            return;
        }

        // Find and update the comment in the loaded descendants' collection.
        $this->loadedDescendants[$rootId] = $this->loadedDescendants[$rootId]->map(function (Comment $descendant) use ($comment): Comment {
            if ($descendant->id === $comment->id) {
                $freshComment = $comment->fresh();
                if ($freshComment) {
                    $freshComment->loadCount('reactions');
                    $freshComment->load('user');

                    return $freshComment;
                }
            }

            return $descendant;
        });
    }

    /**
     * Get the commentable model's ID.
     */
    protected function getCommentableId(): int|string
    {
        /** @var Model&Commentable<Model> $model */
        $model = $this->commentable;

        /** @var int|string */
        return $model->getKey();
    }
};
