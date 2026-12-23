<?php

declare(strict_types=1);

namespace App\Actions\Staff;

use App\Enums\PublishingBlockKind;
use App\Exceptions\StaffActionException;
use App\Facades\Track;
use App\Models\Addon;
use App\Models\Mod;
use App\Models\User;
use App\Services\ModeratorChatService;
use App\Support\HomepageSectionCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class UnblockFromPublishing
{
    public function __construct(private ModeratorChatService $chat) {}

    public function restorableCount(User $target, PublishingBlockKind $kind): int
    {
        return $this->restorable($target, $kind)->count();
    }

    /**
     * Returns how many were republished.
     */
    public function execute(User $staff, User $target, PublishingBlockKind $kind, bool $republish, string $reason, string $userMessage): int
    {
        Gate::forUser($staff)->authorize('unblockFromPublishing', $target);

        /** @var array{0: list<int>, 1: int} $result */
        $result = DB::transaction(function () use ($staff, $target, $kind, $republish): array {
            $locked = User::query()->whereKey($target->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($staff)->authorize('unblockFromPublishing', $locked);

            if ($locked->publishingBlocks()->where('kind', $kind)->delete() === 0) {
                throw StaffActionException::because(sprintf('This member is not blocked from %s.', $kind->noun()));
            }

            $restorable = $this->restorable($locked, $kind);

            if (! $republish) {
                return [[], $restorable->toBase()->update(['pre_block_published_at' => null])];
            }

            $ids = $restorable->pluck('id')->all();

            // MySQL applies SET left to right, so the date has to be copied back before it is cleared.
            $restorable->whereKey($ids)->toBase()->update(['published_at' => DB::raw('pre_block_published_at'), 'pre_block_published_at' => null]);

            return [$ids, 0];
        });

        [$ids, $leftUnpublished] = $result;

        if ($kind === PublishingBlockKind::Mod) {
            HomepageSectionCache::flushModSections();
        }

        $target->unsetRelation('publishingBlocks');

        $event = Track::eventSync($kind->unblockEvent(), $target, [$kind->value.'_ids' => $ids], isModerationAction: true, reason: $reason);

        $this->chat->postActionEntry($event, $target, $userMessage."\n\n".$this->consequence($kind, count($ids), $leftUnpublished));

        // What Scout's searchable() macro calls, which PHPStan can't see.
        $subjects = $kind->unscopedQuery()->whereKey($ids)->get()->filter->shouldBeSearchable();
        $subjects->first()?->queueMakeSearchable($subjects);

        return count($ids);
    }

    /**
     * What a block unpublished and the member still owns.
     *
     * @return Builder<Mod>|Builder<Addon>
     */
    private function restorable(User $target, PublishingBlockKind $kind): Builder
    {
        return $kind->ownedBy($target)->whereNull('published_at')->whereNotNull('pre_block_published_at');
    }

    private function consequence(PublishingBlockKind $kind, int $republished, int $leftUnpublished): string
    {
        $outcome = match (true) {
            $republished > 0 => sprintf('This republished %d %s. ', $republished, $kind->noun($republished)),
            $leftUnpublished === 1 => sprintf('1 %s stays unpublished until you publish it. ', $kind->noun(1)),
            $leftUnpublished > 1 => sprintf('%d %s stay unpublished until you publish them. ', $leftUnpublished, $kind->noun()),
            default => '',
        };

        return $outcome.sprintf('You can create, edit and publish %s again.', $kind->noun());
    }
}
