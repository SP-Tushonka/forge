<?php

declare(strict_types=1);

namespace App\Actions\Staff;

use App\Enums\PublishingBlockKind;
use App\Exceptions\StaffActionException;
use App\Facades\Track;
use App\Models\Addon;
use App\Models\PublishingBlock;
use App\Models\Scopes\PublishedScope;
use App\Models\User;
use App\Services\ModeratorChatService;
use App\Support\HomepageSectionCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class BlockFromPublishing
{
    public function __construct(private ModeratorChatService $chat) {}

    /**
     * What a block would take down: the member's own items, and other members' addons on their mods.
     *
     * @return array{own: int, others: int}
     */
    public function affected(User $target, PublishingBlockKind $kind): array
    {
        $own = $kind->ownedBy($target)->whereNotNull('published_at');

        $others = $kind === PublishingBlockKind::Mod
            ? Addon::query()
                ->withoutGlobalScope(PublishedScope::class)
                ->where('published_at', '<=', now())
                ->where('owner_id', '!=', $target->id)
                ->whereIn('mod_id', (clone $own)->select('id'))
                ->count()
            : 0;

        return ['own' => $own->count(), 'others' => $others];
    }

    public function execute(User $staff, User $target, PublishingBlockKind $kind, string $reason, string $userMessage): PublishingBlock
    {
        Gate::forUser($staff)->authorize('blockFromPublishing', $target);

        /** @var array{0: PublishingBlock, 1: list<int>} $result */
        $result = DB::transaction(function () use ($staff, $target, $kind, $reason): array {
            $locked = User::query()->whereKey($target->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($staff)->authorize('blockFromPublishing', $locked);

            if ($locked->publishingBlocks()->where('kind', $kind)->exists()) {
                throw StaffActionException::because(sprintf('This member is already blocked from %s.', $kind->noun()));
            }

            $block = PublishingBlock::query()->create([
                'user_id' => $locked->id,
                'kind' => $kind,
                'blocked_by_id' => $staff->id,
                'reason' => $reason,
            ]);

            // Lifting this block must not bring back what an earlier one took down.
            $kind->ownedBy($locked)->whereNotNull('pre_block_published_at')->toBase()->update(['pre_block_published_at' => null]);

            $published = $kind->ownedBy($locked)->whereNotNull('published_at');
            $ids = $published->pluck('id')->all();

            // MySQL applies SET left to right, so the copy has to come first.
            $published->whereKey($ids)->toBase()->update(['pre_block_published_at' => DB::raw('published_at'), 'published_at' => null]);

            return [$block, $ids];
        });

        [$block, $ids] = $result;

        if ($kind === PublishingBlockKind::Mod) {
            HomepageSectionCache::flushModSections();
        }

        $target->unsetRelation('publishingBlocks');

        $event = Track::eventSync($kind->blockEvent(), $target, [$kind->value.'_ids' => $ids], isModerationAction: true, reason: $reason);

        $this->chat->postActionEntry($event, $target, $userMessage."\n\n".$this->consequence($kind, count($ids)));

        // What Scout's unsearchable() macro calls, which PHPStan can't see.
        $subjects = $kind->unscopedQuery()->whereKey($ids)->get();
        $subjects->first()?->queueRemoveFromSearch($subjects);

        return $block;
    }

    private function consequence(PublishingBlockKind $kind, int $unpublished): string
    {
        $line = sprintf('Until the block is lifted, you can only delete your %s.', $kind->noun());

        return $unpublished === 0 ? $line : sprintf('This unpublished %d %s. %s', $unpublished, $kind->noun($unpublished), $line);
    }
}
