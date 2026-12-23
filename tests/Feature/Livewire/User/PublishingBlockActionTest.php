<?php

declare(strict_types=1);

use App\Actions\Staff\BlockFromPublishing;
use App\Enums\PublishingBlockKind;
use App\Enums\ReportStatus;
use App\Enums\TrackingEventType;
use App\Models\Addon;
use App\Models\Mod;
use App\Models\PublishingBlock;
use App\Models\TrackingEvent;
use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

function publishingBlockAction(User $viewer, User $target, PublishingBlockKind $kind = PublishingBlockKind::Mod): Testable
{
    return Livewire::actingAs($viewer)->test('user.publishing-block-action', ['user' => $target, 'kind' => $kind]);
}

beforeEach(function (): void {
    Notification::fake();
    $this->withoutDefer();
    $this->staff = User::factory()->admin()->create();
    $this->target = User::factory()->create();
});

it('says what the block will do before confirming', function (): void {
    $mods = Mod::factory()->count(2)->create(['owner_id' => $this->target->id]);
    Addon::factory()->create(['mod_id' => $mods->first()->id, 'published_at' => now()->subDay()]);

    publishingBlockAction($this->staff, $this->target)
        ->assertDontSee('This unpublishes')
        ->call('openModal')
        ->assertSee('Block from Mods: '.$this->target->name)
        ->assertSee('This unpublishes 2 mods right away.')
        ->assertSee('The page of 1 addon by another member on those mods will be unavailable too.')
        ->assertSee('Until the block is lifted, they can only delete their mods.')
        ->assertSee('Block and unpublish 2 mods');

    Addon::factory()->create(['mod_id' => $mods->last()->id, 'published_at' => now()->subDay()]);

    publishingBlockAction($this->staff, $this->target)
        ->call('openModal')
        ->assertSee('The pages of 2 addons by other members on those mods will be unavailable too.');
});

it('uses singular wording for one mod', function (): void {
    $mod = Mod::factory()->create(['owner_id' => $this->target->id]);
    Addon::factory()->create(['mod_id' => $mod->id, 'published_at' => now()->subDay()]);

    publishingBlockAction($this->staff, $this->target)
        ->call('openModal')
        ->assertSee('This unpublishes 1 mod right away.')
        ->assertSee('The page of 1 addon by another member on that mod will be unavailable too.')
        ->assertSee('Block and unpublish 1 mod')
        ->assertDontSee('unpublish 1 mods');
});

it('leaves out the counts when there is nothing to unpublish', function (): void {
    publishingBlockAction($this->staff, $this->target, PublishingBlockKind::Addon)
        ->call('openModal')
        ->assertSee('Block from Addons: '.$this->target->name)
        ->assertSeeInOrder(['Cancel', 'Block from Addons'])
        ->assertSee('Until the block is lifted, they can only delete their addons.')
        ->assertDontSee('This unpublishes')
        ->assertDontSee('will be unavailable too')
        ->assertDontSee('Block and unpublish');
});

it('requires a reason and a message', function (): void {
    publishingBlockAction($this->staff, $this->target)
        ->set('reason', '')
        ->set('userMessage', '   ')
        ->call('submitBlock')
        ->assertHasErrors(['reason' => 'required', 'userMessage' => 'required'])
        ->set('reason', str_repeat('a', 1001))
        ->set('userMessage', str_repeat('a', 1001))
        ->call('submitBlock')
        ->assertHasErrors(['reason' => 'max', 'userMessage' => 'max']);

    expect(PublishingBlock::query()->count())->toBe(0);
});

it('blocks the member and reloads the profile', function (): void {
    $mod = Mod::factory()->create(['owner_id' => $this->target->id]);

    publishingBlockAction($this->staff, $this->target)
        ->set('reason', 'Repeated reuploads')
        ->set('userMessage', 'Please stop.')
        ->call('submitBlock')
        ->assertHasNoErrors()
        ->assertRedirect(route('user.show', ['userId' => $this->target->id, 'slug' => $this->target->slug]));

    expect(PublishingBlock::query()->where('user_id', $this->target->id)->sole()->kind)->toBe(PublishingBlockKind::Mod)
        ->and($mod->fresh()->published_at)->toBeNull();
});

it('offers to republish, ticked by default', function (): void {
    Mod::factory()->count(2)->create(['owner_id' => $this->target->id]);
    $this->actingAs($this->staff);
    resolve(BlockFromPublishing::class)->execute($this->staff, $this->target, PublishingBlockKind::Mod, 'Reason', 'Message');

    publishingBlockAction($this->staff, $this->target)
        ->assertSee('Unblock from Mods')
        ->assertSet('republish', true)
        ->call('openModal')
        ->assertSee('Republish the 2 mods this block unpublished')
        ->assertSee('They return with their original publish dates.');
});

it('hides the republish box with nothing to republish', function (): void {
    PublishingBlock::factory()->for($this->target)->create();

    publishingBlockAction($this->staff, $this->target)
        ->call('openModal')
        ->assertSee('Unblock from Mods: '.$this->target->name)
        ->assertDontSee('Republish the');
});

it('lifts the block without republishing when unticked', function (): void {
    $mod = Mod::factory()->create(['owner_id' => $this->target->id]);
    $this->actingAs($this->staff);
    resolve(BlockFromPublishing::class)->execute($this->staff, $this->target, PublishingBlockKind::Mod, 'Reason', 'Message');

    publishingBlockAction($this->staff, $this->target)
        ->set('republish', false)
        ->set('reason', 'Appeal accepted')
        ->set('userMessage', 'You are unblocked.')
        ->call('submitUnblock')
        ->assertHasNoErrors()
        ->assertRedirect(route('user.show', ['userId' => $this->target->id, 'slug' => $this->target->slug]));

    expect(PublishingBlock::query()->count())->toBe(0)
        ->and($mod->fresh()->published_at)->toBeNull()
        ->and($mod->fresh()->pre_block_published_at)->toBeNull();
});

it('says so when someone else blocked the member first', function (): void {
    $component = publishingBlockAction($this->staff, $this->target)->call('openModal');

    $other = User::factory()->admin()->create();
    resolve(BlockFromPublishing::class)->execute($other, $this->target, PublishingBlockKind::Mod, 'First', 'First message');

    $component->set('reason', 'Second')
        ->set('userMessage', 'Second message')
        ->call('submitBlock')
        ->assertSet('showModal', false)
        ->assertNoRedirect()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'This member is already blocked from mods.')
        ->call('openModal')
        ->assertSet('reason', '')
        ->assertSet('userMessage', '');

    expect(TrackingEvent::query()->where('event_name', TrackingEventType::USER_MOD_BLOCK->value)->count())->toBe(1);
});

it('resolves a linked report', function (): void {
    $report = pendingReportOn($this->target);

    publishingBlockAction($this->staff, $this->target)
        ->call('openModal')
        ->set('reason', 'Repeated reuploads')
        ->set('userMessage', 'Please stop.')
        ->set('moderationReportId', $report->id)
        ->set('moderationResolveReport', true)
        ->call('submitBlock')
        ->assertHasNoErrors()
        ->assertSet('moderationReportId', null);

    $events = $report->actions()->with('trackingEvent')->get()->map(fn ($action): string => $action->trackingEvent->event_name)->all();

    expect($events)->toBe([TrackingEventType::USER_MOD_BLOCK->value])
        ->and($report->fresh()->status)->toBe(ReportStatus::RESOLVED);
});

it('forbids moderators and senior moderators', function (string $role): void {
    $viewer = User::factory()->{$role}()->create();

    publishingBlockAction($viewer, $this->target)
        ->set('reason', 'x')
        ->set('userMessage', 'y')
        ->call('submitBlock')
        ->assertForbidden();

    expect(PublishingBlock::query()->count())->toBe(0);

    PublishingBlock::factory()->for($this->target)->create();

    publishingBlockAction($viewer, $this->target)
        ->set('reason', 'x')
        ->set('userMessage', 'y')
        ->call('submitUnblock')
        ->assertForbidden();

    expect(PublishingBlock::query()->count())->toBe(1);
})->with(['moderator', 'seniorModerator']);
