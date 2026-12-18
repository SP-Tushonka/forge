<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Commentable;
use App\Contracts\Reactable;
use App\Contracts\Reportable;
use App\Contracts\Trackable;
use App\Enums\EmojiSurface;
use App\Enums\SpamStatus;
use App\Observers\CommentObserver;
use App\Support\Akismet\SpamCheckResult;
use App\Support\Markdown\EmojiRenderContext;
use App\Traits\HasReactions;
use App\Traits\HasReports;
use Carbon\CarbonImmutable;
use Database\Factories\CommentFactory;
use GrahamCampbell\Markdown\Facades\Markdown;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Override;
use Shetabit\Visitor\Models\Visit;
use Shetabit\Visitor\Traits\Visitable;
use Stevebauman\Purify\Facades\Purify;

/**
 * @property int $id
 * @property int|null $hub_id
 * @property int $user_id
 * @property int $commentable_id
 * @property string $commentable_type
 * @property string|null $commentable_version
 * @property string $user_ip
 * @property string $user_agent
 * @property string $referrer
 * @property int|null $parent_id
 * @property int|null $root_id
 * @property SpamStatus $spam_status
 * @property array<string, mixed>|null $spam_metadata
 * @property CarbonImmutable|null $spam_checked_at
 * @property int $spam_recheck_count
 * @property CarbonImmutable|null $spam_reviewed_at
 * @property int|null $spam_reviewed_by
 * @property CarbonImmutable|null $edited_at
 * @property CarbonImmutable|null $deleted_at
 * @property int|null $deleted_by
 * @property bool $hidden_by_deletion
 * @property CarbonImmutable|null $pinned_at
 * @property int|null $pinned_by
 * @property CarbonImmutable|null $staff_moderated_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $body
 * @property string $body_html
 * @property-read User $user
 * @property-read Model $commentable
 * @property-read Collection<int, Comment> $replies
 * @property-read int $replies_count
 * @property-read Comment|null $parent
 * @property-read Collection<int, Reaction> $reactions
 * @property-read int $reactions_count
 * @property-read Collection<int, Comment> $descendants
 * @property-read int $descendants_count
 * @property-read Comment|null $root
 * @property-read Collection<int, Visit> $visitLogs
 * @property-read int $visit_logs_count
 * @property-read Collection<int, Report> $reports
 * @property-read int $reports_count
 * @property-read Collection<int, CommentVersion> $versions
 * @property-read int $versions_count
 * @property-read CommentVersion|null $latestVersion
 */
#[ObservedBy([CommentObserver::class])]
final class Comment extends Model implements Reactable, Reportable, Trackable
{
    /** @use HasFactory<CommentFactory> */
    use HasFactory;

    /** @use HasReactions<self> */
    use HasReactions;

    /** @use HasReports<Comment> */
    use HasReports;

    use Visitable;

    /**
     * Always eager load latestVersion since the body accessor depends on it.
     *
     * @var list<string>
     */
    protected $with = ['latestVersion'];

    /**
     * Recompute hidden_by_deletion for a whole thread: the top comment and every row whose root_id is $rootId.
     *
     * A comment is hidden when its parent is deleted or hidden itself. Writes go through the query builder so no
     * model events fire and updated_at stays untouched. Locking the top comment first serialises concurrent recomputes
     * of one thread, so none writes flags from a read made before another's delete or restore committed.
     */
    public static function refreshThreadVisibility(int $rootId): void
    {
        DB::transaction(function () use ($rootId): void {
            DB::table('comments')->where('id', $rootId)->lockForUpdate()->first();

            $rows = DB::table('comments')
                ->where(fn (QueryBuilder $query): QueryBuilder => $query->where('id', $rootId)->orWhere('root_id', $rootId))
                ->lockForUpdate()
                ->get(['id', 'parent_id', 'deleted_at', 'hidden_by_deletion'])
                ->keyBy('id');

            $hidden = [];
            $resolve = function (int $id) use (&$resolve, &$hidden, $rows, $rootId): bool {
                if (array_key_exists($id, $hidden)) {
                    return $hidden[$id];
                }

                $storedParentId = $rows->get($id)?->parent_id;
                $fallbackParentId = $id === $rootId ? null : $rootId;
                $parentId = is_numeric($storedParentId) ? (int) $storedParentId : $fallbackParentId;
                $parent = $parentId === null ? null : $rows->get($parentId);

                return $hidden[$id] = $parent !== null
                    && ($parent->deleted_at !== null || $resolve($parentId));
            };

            $hide = [];
            $unhide = [];

            foreach ($rows as $id => $row) {
                $shouldHide = $resolve((int) $id);

                if ($shouldHide && ! $row->hidden_by_deletion) {
                    $hide[] = $id;
                } elseif (! $shouldHide && $row->hidden_by_deletion) {
                    $unhide[] = $id;
                }
            }

            if ($hide !== []) {
                DB::table('comments')->whereIn('id', $hide)->update(['hidden_by_deletion' => true]);
            }

            if ($unhide !== []) {
                DB::table('comments')->whereIn('id', $unhide)->update(['hidden_by_deletion' => false]);
            }
        }, 3);
    }

    /**
     * The relationship between a comment and it's user.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The relationship between a comment and the model it belongs to.
     *
     * @return MorphTo<Model, $this>
     */
    public function commentable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * The relationship between a comment and its replies.
     *
     * @return HasMany<Comment, $this>
     */
    public function replies(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * The relationship between a comment and its parent comment.
     *
     * @return BelongsTo<Comment, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * The relationship between a comment and its root comment.
     *
     * @return BelongsTo<Comment, $this>
     */
    public function root(): BelongsTo
    {
        return $this->belongsTo(self::class, 'root_id');
    }

    /**
     * The relationship between a comment and its descendants.
     *
     * @return HasMany<Comment, $this>
     */
    public function descendants(): HasMany
    {
        return $this->hasMany(self::class, 'root_id');
    }

    /**
     * A deleted comment keeps its reaction counts visible but takes no new ones.
     */
    public function canReceiveReactions(): bool
    {
        return ! $this->isDeleted();
    }

    /**
     * All versions of this comment, newest first.
     *
     * @return HasMany<CommentVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(CommentVersion::class)->orderByDesc('version_number');
    }

    /**
     * The latest version of this comment.
     *
     * @return HasOne<CommentVersion, $this>
     */
    public function latestVersion(): HasOne
    {
        return $this->hasOne(CommentVersion::class)->latestOfMany('version_number');
    }

    /**
     * Check if this comment has been edited (has more than one version).
     */
    public function hasBeenEdited(): bool
    {
        return $this->edited_at !== null;
    }

    /**
     * Get the count of versions for this comment.
     */
    public function getVersionCount(): int
    {
        return $this->versions()->count();
    }

    /**
     * Check if this comment is a root comment (no parent).
     */
    public function isRoot(): bool
    {
        return $this->parent_id === null;
    }

    /**
     * Check if this comment has been deleted.
     */
    public function isDeleted(): bool
    {
        return $this->deleted_at !== null;
    }

    /**
     * Check if this comment is deleted or sits below a deleted comment in its reply chain.
     */
    public function isHiddenFromPublic(): bool
    {
        if ($this->isDeleted()) {
            return true;
        }

        return $this->hidden_by_deletion === true;
    }

    /**
     * Every comment below this one in its reply chain, not including itself.
     *
     * A reply cannot use descendants(): that relation is keyed on root_id, which for a reply would pull in its
     * siblings and cousins, so the parent_id chain is walked one generation at a time instead. That includes an orphan
     * (a reply whose parent was hard deleted, leaving parent_id null but root_id set).
     *
     * @return list<int>
     */
    public function chainIds(): array
    {
        if ($this->root_id === null) {
            /** @var list<int> $ids */
            $ids = $this->descendants()->pluck('id')->all();

            return $ids;
        }

        $allIds = [];
        $frontier = [$this->id];

        while (true) {
            /** @var list<int> $childIds */
            $childIds = self::query()
                ->whereIn('parent_id', $frontier)
                ->pluck('id')
                ->all();

            if ($childIds === []) {
                break;
            }

            array_push($allIds, ...$childIds);
            $frontier = $childIds;
        }

        return $allIds;
    }

    /**
     * Check if this comment is pinned.
     */
    public function isPinned(): bool
    {
        return $this->pinned_at !== null;
    }

    /**
     * Check whether staff have already ruled on this comment
     */
    public function isStaffModerated(): bool
    {
        return $this->staff_moderated_at !== null;
    }

    /**
     * Record that staff have ruled on this comment
     */
    public function recordStaffRuling(): void
    {
        $this->update(['staff_moderated_at' => now()]);
    }

    /**
     * Generate the URL to view this specific comment.
     */
    public function getUrl(): ?string
    {
        /** @var Commentable<Model>|null $commentable */
        $commentable = $this->commentable;

        if ($commentable === null) {
            return null;
        }

        return $commentable->getCommentableUrl().'#'.$this->getHashId();
    }

    /**
     * Generate the hash ID for this comment.
     */
    public function getHashId(): string
    {
        /** @var Commentable<Model>|null $commentable */
        $commentable = $this->commentable;
        $tabHash = $commentable?->getCommentTabHash();

        return $tabHash ? $tabHash.'-comment-'.$this->id : 'comment-'.$this->id;
    }

    /**
     * Get the URL to view this trackable resource.
     */
    public function getTrackingUrl(): string
    {
        return $this->getUrl() ?? '';
    }

    /**
     * Get the display title for this trackable resource.
     */
    public function getTrackingTitle(): string
    {
        /** @var Commentable<Model>|null $commentable */
        $commentable = $this->commentable;

        if ($commentable === null) {
            return 'Comment';
        }

        if ($commentable instanceof User) {
            return sprintf("Comment on %s's profile", $commentable->name);
        }

        // Read without ->name: issues and lists have no name, and strict mode throws on a missing attribute.
        $name = $commentable instanceof Model ? $commentable->getAttributeValue('name') : null;

        return is_string($name) && $name !== '' ? 'Comment on '.$name : 'Comment';
    }

    /**
     * Get the snapshot data to store for this trackable resource.
     *
     * @return array<string, mixed>
     */
    public function getTrackingSnapshot(): array
    {
        return [
            'comment_body' => $this->body,
            'comment_user_name' => $this->user->name,
        ];
    }

    /**
     * Get contextual information about this trackable resource.
     */
    public function getTrackingContext(): string
    {
        return $this->body;
    }

    /**
     * Update the root_id of this comment
     */
    public function updateRootId(): void
    {
        $this->root_id = $this->isRoot() ? null : $this->resolveRootId();

        $this->saveQuietly();
    }

    /**
     * Update the root_id of all descendants of this comment in a single query.
     *
     * Uses a recursive CTE to find all descendant IDs, then bulk-updates
     * them instead of loading and saving each child individually.
     */
    public function updateChildRootIds(): void
    {
        DB::update(<<<'SQL'
            UPDATE comments
            SET root_id = ?
            WHERE id IN (
                WITH RECURSIVE descendants AS (
                    SELECT id FROM comments WHERE parent_id = ?
                    UNION ALL
                    SELECT c.id FROM comments c INNER JOIN descendants d ON c.parent_id = d.id
                )
                SELECT id FROM descendants
            )
            SQL, [$this->root_id, $this->id]);
    }

    /**
     * Check if this comment has been identified as spam.
     */
    public function isSpam(): bool
    {
        return $this->spam_status === SpamStatus::SPAM;
    }

    /**
     * Check if this comment has been verified as clean (not spam).
     */
    public function isSpamClean(): bool
    {
        return $this->spam_status === SpamStatus::CLEAN;
    }

    /**
     * Check if this comment is awaiting spam verification.
     */
    public function isPendingSpamCheck(): bool
    {
        return $this->spam_status === SpamStatus::PENDING;
    }

    /**
     * Mark this comment as spam based on Akismet API results.
     */
    public function markAsSpamFromApiResult(SpamCheckResult $result, bool $quiet = false): void
    {
        $this->updateSpamState($result->getSpamStatus(), $result->metadata, $quiet);
    }

    /**
     * Mark this comment as clean (not spam).
     *
     * @param  array<string, mixed>  $metadata
     */
    public function markAsClean(array $metadata = [], bool $quiet = false): void
    {
        $this->updateSpamState(SpamStatus::CLEAN, $metadata, $quiet);
    }

    /**
     * Check if this comment can be rechecked for spam.
     */
    public function canBeRechecked(): bool
    {
        return $this->spam_recheck_count < config()->integer('comments.spam.max_recheck_attempts', 3);
    }

    /**
     * Mark this comment as ham (not spam).
     *
     * Typically used when a moderator manually approves a comment which was incorrectly flagged as spam.
     */
    public function markAsHam(bool $quiet = false): void
    {
        $this->updateSpamState(SpamStatus::CLEAN, ['manually_approved' => true, 'approved_at' => now()->toISOString()], $quiet);
    }

    /**
     * Mark this comment as spam by moderator action.
     *
     * Used when a moderator manually flags a comment as spam without API involvement.
     */
    public function markAsSpamByModerator(int $moderatorId, bool $quiet = false): void
    {
        $this->updateSpamState(SpamStatus::SPAM, [
            'manually_marked' => true,
            'marked_by' => $moderatorId,
            'marked_at' => now()->toISOString(),
        ], $quiet);
    }

    /**
     * Confirm that an already-spam comment was correctly flagged.
     *
     * Records the reviewer so the comment is excluded from the review queue; the original Akismet metadata is left intact.
     */
    public function confirmSpamByModerator(int $moderatorId, bool $quiet = false): void
    {
        $this->spam_reviewed_at = now();
        $this->spam_reviewed_by = $moderatorId;

        $quiet ? $this->saveQuietly() : $this->save();
    }

    /**
     * Mark an already-reviewed spam comment as needing review again.
     */
    public function resetSpamStateForRecheck(bool $quiet = false): void
    {
        $this->spam_metadata = null;
        $this->spam_checked_at = null;
        $this->spam_recheck_count = 0;
        $this->spam_reviewed_at = null;
        $this->spam_reviewed_by = null;

        $quiet ? $this->saveQuietly() : $this->save();
    }

    /**
     * Get a human-readable display name for the reportable model.
     */
    public function getReportableDisplayName(): string
    {
        return 'comment';
    }

    /**
     * Get the title of the reportable model.
     */
    public function getReportableTitle(): string
    {
        return 'comment #'.$this->id;
    }

    /**
     * Get an excerpt of the reportable content for display in notifications.
     */
    public function getReportableExcerpt(): ?string
    {
        return $this->body ? Str::words($this->body, 15, '...') : null;
    }

    /**
     * Get the URL to view the reportable content.
     */
    public function getReportableUrl(): string
    {
        return $this->getUrl() ?? '';
    }

    /**
     * Get the comment body processed as HTML with light markdown formatting.
     *
     * @return Attribute<string, never>
     */
    protected function bodyHtml(): Attribute
    {
        return Attribute::make(
            get: function (): string {
                /** @var string $clean */
                $clean = Purify::config('comments')->clean(
                    EmojiRenderContext::scoped(
                        EmojiSurface::Comments,
                        fn (): string => Markdown::convert($this->body)->getContent(),
                    )
                );

                return $clean;
            }
        )->shouldCache();
    }

    /**
     * Get the comment body from the latest version.
     *
     * @return Attribute<string, never>
     */
    protected function body(): Attribute
    {
        return Attribute::make(
            get: fn (): string => $this->latestVersion?->body ?? '', // @phpstan-ignore nullsafe.neverNull
        );
    }

    /**
     * Scope a query to only include clean (non-spam) comments.
     *
     * @param  Builder<Comment>  $query
     */
    #[Scope]
    protected function clean(Builder $query): void
    {
        $query->where('spam_status', SpamStatus::CLEAN->value);
    }

    /**
     * Scope a query to only include comments marked as spam.
     *
     * @param  Builder<Comment>  $query
     */
    #[Scope]
    protected function spam(Builder $query): void
    {
        $query->where('spam_status', SpamStatus::SPAM->value);
    }

    /**
     * Scope a query to only include comments pending spam verification.
     *
     * @param  Builder<Comment>  $query
     */
    #[Scope]
    protected function pendingSpamCheck(Builder $query): void
    {
        $query->where('spam_status', SpamStatus::PENDING->value);
    }

    /**
     * Scope a query to only include spam comments awaiting moderator review.
     *
     * @param  Builder<Comment>  $query
     */
    #[Scope]
    protected function pendingSpamReview(Builder $query): void
    {
        $query->spam()
            ->whereNull('deleted_at')
            ->whereNull('spam_reviewed_at');
    }

    /**
     * Scope a query to comments that are neither deleted nor below a deleted comment.
     *
     * @param  Builder<Comment>  $query
     */
    #[Scope]
    protected function shownToPublic(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('deleted_at'))
            ->where($query->qualifyColumn('hidden_by_deletion'), false);
    }

    /**
     * Scope a query to only include comments visible to a user.
     *
     * The scope only knows the user, so a caller that knows the commentable passes $seesDeleted for the viewer who
     * moderates its comments.
     *
     * @param  Builder<Comment>  $query
     */
    #[Scope]
    protected function visibleToUser(Builder $query, ?User $user = null, bool $seesDeleted = false): void
    {
        // Moderators and admins see everything.
        if ($user instanceof User && $user->isModOrAdmin()) {
            return;
        }

        if (! $seesDeleted) {
            $query->shownToPublic();
        }

        // Guests only see clean comments.
        if (! $user instanceof User) {
            $query->clean();

            return;
        }

        // Regular users can see clean comments and their own comments.
        $query->where(function (Builder $q) use ($user): void {
            $q->clean()->orWhere('user_id', $user->id);
        });
    }

    /**
     * The attributes that should be cast to native types.
     *
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'spam_status' => SpamStatus::class,
            'spam_metadata' => 'array',
            'spam_checked_at' => 'datetime',
            'spam_reviewed_at' => 'datetime',
            'edited_at' => 'datetime',
            'deleted_at' => 'datetime',
            'deleted_by' => 'integer',
            'hidden_by_deletion' => 'boolean',
            'pinned_by' => 'integer',
            'pinned_at' => 'datetime',
            'staff_moderated_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * Update the spam state of this comment.
     *
     * @param  array<string, mixed>  $metadata
     */
    private function updateSpamState(SpamStatus $status, array $metadata, bool $quiet = false): void
    {
        $this->spam_status = $status;
        $this->spam_metadata = $metadata;
        $this->spam_checked_at = now();

        $quiet ? $this->saveQuietly() : $this->save();
    }

    /**
     * Resolve the root_id of this comment by traversing the parent_id chain in a single query.
     *
     * Uses a recursive CTE instead of a while-loop to avoid N+1 queries
     * for deeply nested comment threads. When the topmost ancestor is an orphan (parent_id null, root_id set), its
     * root_id is the real top comment.
     */
    private function resolveRootId(): ?int
    {
        if ($this->isRoot()) {
            return $this->id;
        }

        if ($this->parent_id === null) {
            return null;
        }

        $result = DB::select(<<<'SQL'
            WITH RECURSIVE ancestors AS (
                SELECT id, parent_id, root_id
                FROM comments
                WHERE id = ?
                UNION ALL
                SELECT c.id, c.parent_id, c.root_id
                FROM comments c
                INNER JOIN ancestors a ON a.parent_id = c.id
            )
            SELECT COALESCE(root_id, id) AS id FROM ancestors WHERE parent_id IS NULL LIMIT 1
            SQL, [$this->parent_id]);

        /** @var array<int, object{id: int}> $result */
        return $result[0]->id ?? $this->parent_id;
    }
}
