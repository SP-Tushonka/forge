<?php

declare(strict_types=1);

use App\Actions\Staff\BlockFromPublishing;
use App\Enums\PublishingBlockKind;
use App\Enums\TrackingEventType;
use App\Exceptions\StaffActionException;
use App\Models\Addon;
use App\Models\Mod;
use App\Models\PublishingBlock;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Support\HomepageSectionCache;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Laravel\Scout\Jobs\RemoveFromSearch;

function runBlock(User $target, PublishingBlockKind $kind = PublishingBlockKind::Mod): PublishingBlock
{
    return resolve(BlockFromPublishing::class)->execute(auth()->user(), $target, $kind, 'Repeated reuploads', 'Please stop.');
}

beforeEach(function (): void {
    Notification::fake();
    $this->freezeSecond();
    $this->staff = User::factory()->admin()->create();
    $this->target = User::factory()->create();
    $this->actingAs($this->staff);
});

it('blocks the member and unpublishes what they own', function (): void {
    $published = now()->subWeek()->setSecond(37);
    $scheduled = now()->addWeek()->setSecond(41);
    $owned = ['owner_id' => $this->target->id, 'updated_at' => now()->subMonth()->setSecond(13)];

    $mods = [
        [Mod::factory()->create([...$owned, 'published_at' => $published]), $published],
        [Mod::factory()->create([...$owned, 'published_at' => $scheduled]), $scheduled],
        [Mod::factory()->disabled()->create([...$owned, 'published_at' => $published]), $published],
    ];
    $updatedAt = array_map(fn (array $entry): string => $entry[0]->fresh()->updated_at->toDateTimeString(), $mods);
    $otherMod = Mod::factory()->create(['published_at' => $published]);
    $ownAddon = Addon::factory()->create(['owner_id' => $this->target->id, 'published_at' => $published]);

    $block = runBlock($this->target);

    expect($block->user_id)->toBe($this->target->id)
        ->and($block->kind)->toBe(PublishingBlockKind::Mod)
        ->and($block->blocked_by_id)->toBe($this->staff->id)
        ->and($block->reason)->toBe('Repeated reuploads')
        ->and($this->target->isBlockedFromPublishing(PublishingBlockKind::Mod))->toBeTrue();

    foreach ($mods as $index => [$mod, $date]) {
        $mod = $mod->fresh();
        expect($mod->published_at)->toBeNull()
            ->and($mod->pre_block_published_at?->toDateTimeString())->toBe($date->toDateTimeString())
            ->and($mod->updated_at->toDateTimeString())->toBe($updatedAt[$index]);
    }

    expect($otherMod->fresh()->published_at)->not->toBeNull()
        ->and($ownAddon->fresh()->published_at)->not->toBeNull();
});

it('records one history entry with the reason and the ids', function (): void {
    $mods = Mod::factory()->count(2)->create(['owner_id' => $this->target->id]);

    runBlock($this->target);

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::USER_MOD_BLOCK->value)->sole();
    expect($event->is_moderation_action)->toBeTrue()
        ->and($event->reason)->toBe('Repeated reuploads')
        ->and($event->visitor_id)->toBe($this->staff->id)
        ->and($event->visitable_id)->toBe($this->target->id)
        ->and($event->event_data['mod_ids'])->toEqualCanonicalizing($mods->pluck('id')->all());
});

it('sends the message and the fixed line to the Moderator chat', function (int $mods, string $line): void {
    Mod::factory()->count($mods)->create(['owner_id' => $this->target->id]);

    runBlock($this->target);

    expect(moderatorChatEntriesFor($this->target))->toBe(["**Blocked from mods**\n\nPlease stop.\n\n".$line]);
})->with([
    [0, 'Until the block is lifted, you can only delete your mods.'],
    [1, 'This unpublished 1 mod. Until the block is lifted, you can only delete your mods.'],
    [2, 'This unpublished 2 mods. Until the block is lifted, you can only delete your mods.'],
]);

it('counts what a block would affect', function (): void {
    $mod = Mod::factory()->create(['owner_id' => $this->target->id]);
    Mod::factory()->create(['owner_id' => $this->target->id, 'published_at' => now()->addWeek()]);
    Mod::factory()->disabled()->create(['owner_id' => $this->target->id]);
    Mod::factory()->unpublished()->create(['owner_id' => $this->target->id]);

    Addon::factory()->for($mod)->create();
    Addon::factory()->for($mod)->detached()->create();
    Addon::factory()->for($mod)->create(['published_at' => now()->addWeek()]);
    Addon::factory()->for($mod)->unpublished()->create();
    Addon::factory()->for($mod)->create(['owner_id' => $this->target->id]);
    Addon::factory()->for($mod)->create(['owner_id' => null]);
    Addon::factory()->create();

    $action = resolve(BlockFromPublishing::class);

    expect($action->affected($this->target, PublishingBlockKind::Mod))->toBe(['own' => 3, 'others' => 2])
        ->and($action->affected($this->target, PublishingBlockKind::Addon))->toBe(['own' => 1, 'others' => 0]);
});

it('blocks from addons without touching mods', function (): void {
    $mod = Mod::factory()->create(['owner_id' => $this->target->id]);
    $addon = Addon::factory()->create(['owner_id' => $this->target->id]);

    runBlock($this->target, PublishingBlockKind::Addon);

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::USER_ADDON_BLOCK->value)->sole();
    expect($addon->fresh()->published_at)->toBeNull()
        ->and($addon->fresh()->pre_block_published_at)->not->toBeNull()
        ->and($mod->fresh()->published_at)->not->toBeNull()
        ->and($event->event_data['addon_ids'])->toBe([$addon->id])
        ->and(moderatorChatEntriesFor($this->target))->toBe(["**Blocked from addons**\n\nPlease stop.\n\nThis unpublished 1 addon. Until the block is lifted, you can only delete your addons."]);
});

it('refuses a second block of the same kind', function (): void {
    runBlock($this->target);

    expect(fn (): PublishingBlock => runBlock($this->target))
        ->toThrow(StaffActionException::class, 'This member is already blocked from mods.')
        ->and(PublishingBlock::query()->count())->toBe(1)
        ->and(TrackingEvent::query()->where('event_name', TrackingEventType::USER_MOD_BLOCK->value)->count())->toBe(1)
        ->and(moderatorChatEntriesFor($this->target))->toHaveCount(1);
});

it('drops dates left over from an earlier block', function (): void {
    $mod = Mod::factory()->create([
        'owner_id' => $this->target->id,
        'published_at' => null,
        'pre_block_published_at' => now()->subYear(),
    ]);

    runBlock($this->target);

    expect($mod->fresh()->pre_block_published_at)->toBeNull();
});

it('blocks a permanently banned member', function (): void {
    $mod = Mod::factory()->create(['owner_id' => $this->target->id]);
    $this->target->ban(['comment' => 'Permanent', 'expired_at' => null]);

    runBlock($this->target);

    expect($mod->fresh()->published_at)->toBeNull();
});

it('runs the same number of queries for 2 mods as for 12', function (): void {
    Queue::fake();

    $queries = function (int $mods): int {
        $target = User::factory()->create();
        Mod::factory()->count($mods)->create(['owner_id' => $target->id]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        runBlock($target);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    // The first block of a test also creates the Moderator account and fills caches.
    $queries(1);

    expect($queries(12))->toBe($queries(2));
});

it('takes the mods out of search and off the homepage', function (): void {
    $ids = Mod::factory()->count(2)->create(['owner_id' => $this->target->id])->pluck('id')->sort()->values()->all();
    HomepageSectionCache::remember(HomepageSectionCache::NEWEST, fn (): array => [1]);
    Queue::fake();
    config()->set('scout.queue', true);

    runBlock($this->target);

    Queue::assertPushed(RemoveFromSearch::class, fn (RemoveFromSearch $job): bool => $job->models->pluck('id')->sort()->values()->all() === $ids);
    expect(HomepageSectionCache::remember(HomepageSectionCache::NEWEST, fn (): array => [2]))->toBe([2]);
});

it('refuses everyone but staff', function (?string $role): void {
    $mod = Mod::factory()->create(['owner_id' => $this->target->id]);
    $factory = User::factory();
    $this->actingAs(($role === null ? $factory : $factory->{$role}())->create());

    expect(fn (): PublishingBlock => runBlock($this->target))
        ->toThrow(AuthorizationException::class)
        ->and(PublishingBlock::query()->count())->toBe(0)
        ->and($mod->fresh()->published_at)->not->toBeNull()
        ->and(moderatorChatEntriesFor($this->target))->toBeEmpty();
})->with([
    'member' => [null],
    'moderator' => ['moderator'],
    'senior moderator' => ['seniorModerator'],
]);

it('refuses targets who are staff, moderators or the actor', function (?string $role): void {
    $target = $role === null ? $this->staff : User::factory()->{$role}()->create();

    expect(fn (): PublishingBlock => runBlock($target))
        ->toThrow(AuthorizationException::class)
        ->and(PublishingBlock::query()->count())->toBe(0);
})->with([
    'the actor' => [null],
    'staff' => ['admin'],
    'moderator' => ['moderator'],
    'senior moderator' => ['seniorModerator'],
]);
