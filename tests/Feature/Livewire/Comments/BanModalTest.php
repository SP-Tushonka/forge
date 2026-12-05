<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Enums\TrackingEventType;
use App\Models\Addon;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\SptVersion;
use App\Models\TrackingEvent;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function (): void {
    Queue::fake();
    $this->withoutDefer();
});

/**
 * @return array{subjectType: 'mod'|'addon', subjectId: int}
 */
function commentBanModalProps(Mod|Addon $subject): array
{
    return ['subjectType' => $subject instanceof Addon ? 'addon' : 'mod', 'subjectId' => $subject->id];
}

it('bans with a duration and shows the notice to the banned user', function (): void {
    $mod = Mod::factory()->create();
    $member = User::factory()->create();

    Livewire::actingAs($mod->owner)
        ->test('comments.ban-modal', commentBanModalProps($mod))
        ->dispatch('ban-from-commenting', userId: $member->id)
        ->assertSet('showBanModal', true)
        ->set('duration', '7')
        ->set('reason', 'Trolling the release thread.')
        ->call('ban')
        ->assertHasNoErrors()
        ->assertSet('showBanModal', false)
        ->assertDispatched('comment-ban-updated');

    $ban = $mod->commentBans()->sole();

    expect($ban->user_id)->toBe($member->id)
        ->and($ban->banned_by)->toBe($mod->owner_id)
        ->and($ban->reason)->toBe('Trolling the release thread.')
        ->and($ban->expires_at?->isSameDay(now()->addDays(7)))->toBeTrue();

    Livewire::actingAs($member)
        ->test('comment-component', ['commentable' => $mod])
        ->assertSeeHtml('data-test="comment-banned-notice"')
        ->assertSee("You can't comment on this mod. Your ban ends on");
});

it('requires a reason when staff outside the team ban', function (): void {
    $mod = Mod::factory()->create();
    $moderator = User::factory()->moderator()->create();
    $member = User::factory()->create();

    $component = Livewire::actingAs($moderator)
        ->test('comments.ban-modal', commentBanModalProps($mod))
        ->dispatch('ban-from-commenting', userId: $member->id)
        ->set('reason', '   ')
        ->call('ban')
        ->assertHasErrors(['reason' => 'required']);

    expect($mod->commentBans()->exists())->toBeFalse();

    $component->set('reason', 'Harassing the author')
        ->call('ban')
        ->assertHasNoErrors();

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::COMMENTING_BAN->value)->sole();

    expect($mod->isCommentBanned($member))->toBeTrue()
        ->and($event->is_moderation_action)->toBeTrue()
        ->and($event->reason)->toBe('Harassing the author');
});

it('lets a member holding the box ban from an addon permanently without a reason', function (): void {
    $addon = Addon::factory()->create();
    $holder = User::factory()->create();
    $addon->addCollaborator($holder, [CollaboratorPermission::BanFromComments]);
    $member = User::factory()->create();

    Livewire::actingAs($holder)
        ->test('comments.ban-modal', commentBanModalProps($addon))
        ->dispatch('ban-from-commenting', userId: $member->id)
        ->call('ban')
        ->assertHasNoErrors();

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::COMMENTING_BAN->value)->sole();

    expect($addon->commentBans()->sole()->expires_at)->toBeNull()
        ->and($addon->mod->isCommentBanned($member))->toBeFalse()
        ->and($event->is_moderation_action)->toBeFalse()
        ->and($event->reason)->toBeNull();
});

it('refuses to open for a team member', function (): void {
    $mod = Mod::factory()->create();
    $teammate = User::factory()->create();
    $mod->addCollaborator($teammate, []);

    Livewire::actingAs($mod->owner)
        ->test('comments.ban-modal', commentBanModalProps($mod))
        ->dispatch('ban-from-commenting', userId: $teammate->id)
        ->assertForbidden();
});

it('embeds the dialog on mod and addon pages only for those who can ban there', function (): void {
    SptVersion::factory()->create(['version' => '1.0.0']);
    $mod = Mod::factory()->create();
    ModVersion::factory()->recycle($mod)->create(['spt_version_constraint' => '1.0.0']);
    $addon = Addon::factory()->for($mod)->published()->withVersions(1)->create();
    $holder = User::factory()->create();
    $addon->addCollaborator($holder, [CollaboratorPermission::BanFromComments]);

    $modUrl = route('mod.show', ['modId' => $mod->id, 'slug' => $mod->slug]);
    $addonUrl = route('addon.show', [$addon->id, $addon->slug]);

    $this->actingAs($mod->owner)->get($modUrl)->assertSeeLivewire('comments.ban-modal');
    $this->actingAs($holder)->get($addonUrl)->assertSeeLivewire('comments.ban-modal');
    $this->actingAs($holder)->get($modUrl)->assertOk()->assertDontSeeLivewire('comments.ban-modal');
    $this->actingAs(User::factory()->create())->get($addonUrl)->assertOk()->assertDontSeeLivewire('comments.ban-modal');
});
