<?php

declare(strict_types=1);

use App\Actions\Staff\BlockFromPublishing;
use App\Actions\Staff\UnblockFromPublishing;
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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Laravel\Scout\Jobs\MakeSearchable;

function placeBlock(User $target, PublishingBlockKind $kind = PublishingBlockKind::Mod): void
{
    resolve(BlockFromPublishing::class)->execute(auth()->user(), $target, $kind, 'Repeated reuploads', 'Please stop.');
}

function liftBlock(User $target, bool $republish = true, PublishingBlockKind $kind = PublishingBlockKind::Mod): int
{
    return resolve(UnblockFromPublishing::class)->execute(auth()->user(), $target, $kind, $republish, 'Sorted out', 'Welcome back.');
}

beforeEach(function (): void {
    Notification::fake();
    $this->freezeSecond();
    $this->staff = User::factory()->admin()->create();
    $this->target = User::factory()->create();
    $this->actingAs($this->staff);
});

it('republishes with the original dates', function (): void {
    $published = now()->subWeek()->setSecond(37);
    $scheduled = now()->addWeek()->setSecond(41);
    $owned = ['owner_id' => $this->target->id, 'updated_at' => now()->subMonth()->setSecond(13)];
    $mods = [
        [Mod::factory()->create([...$owned, 'published_at' => $published]), $published],
        [Mod::factory()->create([...$owned, 'published_at' => $scheduled]), $scheduled],
    ];
    $updatedAt = array_map(fn (array $entry): string => $entry[0]->fresh()->updated_at->toDateTimeString(), $mods);
    placeBlock($this->target);

    expect(resolve(UnblockFromPublishing::class)->restorableCount($this->target, PublishingBlockKind::Mod))->toBe(2)
        ->and(liftBlock($this->target))->toBe(2)
        ->and(PublishingBlock::query()->count())->toBe(0)
        ->and($this->target->isBlockedFromPublishing(PublishingBlockKind::Mod))->toBeFalse();

    foreach ($mods as $index => [$mod, $date]) {
        $mod = $mod->fresh();
        expect($mod->published_at?->toDateTimeString())->toBe($date->toDateTimeString())
            ->and($mod->pre_block_published_at)->toBeNull()
            ->and($mod->updated_at->toDateTimeString())->toBe($updatedAt[$index]);
    }

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::USER_MOD_UNBLOCK->value)->sole();
    expect($event->is_moderation_action)->toBeTrue()
        ->and($event->reason)->toBe('Sorted out')
        ->and($event->event_data['mod_ids'])->toEqualCanonicalizing([$mods[0][0]->id, $mods[1][0]->id]);
});

it('leaves everything unpublished when asked to', function (): void {
    $mod = Mod::factory()->create(['owner_id' => $this->target->id]);
    placeBlock($this->target);

    expect(liftBlock($this->target, republish: false))->toBe(0);

    $mod = $mod->fresh();
    expect($mod->published_at)->toBeNull()
        ->and($mod->pre_block_published_at)->toBeNull();

    $this->actingAs($this->target);
    $mod->published_at = now();
    $mod->save();

    expect($mod->fresh()->published_at)->not->toBeNull();
});

it('skips mods that were deleted or transferred meanwhile', function (): void {
    [$kept, $deleted, $transferred] = Mod::factory()->count(3)->create(['owner_id' => $this->target->id])->all();
    placeBlock($this->target);

    Mod::query()->findOrFail($deleted->id)->delete();
    Mod::query()->whereKey($transferred->id)->update(['owner_id' => User::factory()->create()->id]);

    expect(liftBlock($this->target))->toBe(1)
        ->and($kept->fresh()->published_at)->not->toBeNull()
        ->and($transferred->fresh()->published_at)->toBeNull();
});

it('keeps a disabled mod disabled', function (): void {
    $mod = Mod::factory()->disabled()->create(['owner_id' => $this->target->id]);
    placeBlock($this->target);

    liftBlock($this->target);

    expect($mod->fresh()->disabled)->toBeTrue()
        ->and($mod->fresh()->published_at)->not->toBeNull();
});

it('lifts only the kind asked for', function (): void {
    $mod = Mod::factory()->create(['owner_id' => $this->target->id]);
    $addon = Addon::factory()->create(['owner_id' => $this->target->id]);
    placeBlock($this->target);
    placeBlock($this->target, PublishingBlockKind::Addon);

    liftBlock($this->target);

    expect(PublishingBlock::query()->sole()->kind)->toBe(PublishingBlockKind::Addon)
        ->and($mod->fresh()->published_at)->not->toBeNull()
        ->and($addon->fresh()->published_at)->toBeNull()
        ->and($addon->fresh()->pre_block_published_at)->not->toBeNull()
        ->and(liftBlock($this->target, kind: PublishingBlockKind::Addon))->toBe(1)
        ->and($addon->fresh()->published_at)->not->toBeNull()
        ->and(collect(moderatorChatEntriesFor($this->target))->last())->toBe("**Unblocked from addons**\n\nWelcome back.\n\nThis republished 1 addon. You can create, edit and publish addons again.");
});

it('refuses when there is no block', function (): void {
    expect(fn (): int => liftBlock($this->target))
        ->toThrow(StaffActionException::class, 'This member is not blocked from mods.')
        ->and(TrackingEvent::query()->where('event_name', TrackingEventType::USER_MOD_UNBLOCK->value)->count())->toBe(0)
        ->and(moderatorChatEntriesFor($this->target))->toBeEmpty();
});

it('lifts the block of someone who has since become a moderator', function (): void {
    $mod = Mod::factory()->create(['owner_id' => $this->target->id]);
    placeBlock($this->target);
    User::query()->whereKey($this->target->id)->update(['user_role_id' => User::factory()->moderator()->create()->user_role_id]);

    liftBlock($this->target->fresh());

    expect(PublishingBlock::query()->count())->toBe(0)
        ->and($mod->fresh()->published_at)->not->toBeNull();
});

it('puts republished mods back in search', function (): void {
    $mod = visibleMod();
    $disabled = visibleMod();
    $scheduled = visibleMod();
    Mod::query()->whereKey($disabled->id)->update(['owner_id' => $mod->owner_id, 'disabled' => true]);
    Mod::query()->whereKey($scheduled->id)->update(['owner_id' => $mod->owner_id, 'published_at' => now()->addWeek()]);
    // Creating the mods cached the active SPT versions before all of theirs existed.
    Cache::forget('active_spt_versions_for_search');
    placeBlock($mod->owner);
    HomepageSectionCache::remember(HomepageSectionCache::NEWEST, fn (): array => [1]);
    Queue::fake();
    config()->set('scout.queue', true);

    expect(liftBlock($mod->owner))->toBe(3);

    Queue::assertPushed(MakeSearchable::class, fn (MakeSearchable $job): bool => $job->models->pluck('id')->all() === [$mod->id]);
    expect(HomepageSectionCache::remember(HomepageSectionCache::NEWEST, fn (): array => [2]))->toBe([2]);
});

it('keeps the mods down after the blocked account is deleted', function (): void {
    $mod = Mod::factory()->create(['owner_id' => $this->target->id]);
    $teammate = User::factory()->create();
    $mod->addCollaborator($teammate);
    placeBlock($this->target);

    $this->target->delete();
    $mod = $mod->fresh();

    expect(PublishingBlock::query()->count())->toBe(0)
        ->and($mod->owner_id)->toBeNull();

    $this->actingAs($teammate);
    $mod->published_at = now();

    expect(fn (): bool => $mod->save())->toThrow(AuthorizationException::class)
        ->and($mod->fresh()->published_at)->toBeNull();
});

it('sends the right line to the chat', function (int $mods, bool $republish, string $line): void {
    Mod::factory()->count($mods)->create(['owner_id' => $this->target->id]);
    placeBlock($this->target);

    liftBlock($this->target, $republish);

    expect(collect(moderatorChatEntriesFor($this->target))->last())->toBe("**Unblocked from mods**\n\nWelcome back.\n\n".$line);
})->with([
    'republished one' => [1, true, 'This republished 1 mod. You can create, edit and publish mods again.'],
    'republished several' => [2, true, 'This republished 2 mods. You can create, edit and publish mods again.'],
    'one left unpublished' => [1, false, '1 mod stays unpublished until you publish it. You can create, edit and publish mods again.'],
    'several left unpublished' => [2, false, '2 mods stay unpublished until you publish them. You can create, edit and publish mods again.'],
    'nothing to republish' => [0, true, 'You can create, edit and publish mods again.'],
]);

it('refuses everyone but staff', function (?string $role): void {
    PublishingBlock::factory()->for($this->target)->create();
    $factory = User::factory();
    $this->actingAs(($role === null ? $factory : $factory->{$role}())->create());

    expect(fn (): int => liftBlock($this->target))
        ->toThrow(AuthorizationException::class)
        ->and(PublishingBlock::query()->count())->toBe(1)
        ->and(moderatorChatEntriesFor($this->target))->toBeEmpty();
})->with([
    'member' => [null],
    'moderator' => ['moderator'],
    'senior moderator' => ['seniorModerator'],
]);
