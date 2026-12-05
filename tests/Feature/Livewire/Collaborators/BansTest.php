<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Enums\TrackingEventType;
use App\Models\Addon;
use App\Models\CommentBan;
use App\Models\Mod;
use App\Models\ModIssueBan;
use App\Models\TrackingEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function (): void {
    Queue::fake();
});

/**
 * @return array{subjectType: 'mod'|'addon', subjectId: int}
 */
function bansSectionProps(Mod|Addon $subject): array
{
    return ['subjectType' => $subject instanceof Addon ? 'addon' : 'mod', 'subjectId' => $subject->id];
}

function bansPageUrl(Mod|Addon $subject): string
{
    return $subject instanceof Addon
        ? route('addon.collaborators', ['addonId' => $subject->id, 'slug' => $subject->slug])
        : route('mod.collaborators', ['modId' => $subject->id, 'slug' => $subject->slug]);
}

it('shows the bans section to a ban-only member', function (Mod|Addon $subject): void {
    $member = User::factory()->create();
    $subject->addCollaborator($member, [CollaboratorPermission::BanFromComments]);
    $banned = User::factory()->create(['name' => 'Troll']);
    $ban = CommentBan::factory()->for($subject, 'bannable')->create([
        'user_id' => $banned->id,
        'banned_by' => $subject->owner_id,
        'reason' => 'Spamming invite links',
        'expires_at' => now()->addDays(30),
    ]);
    CommentBan::factory()->for($subject, 'bannable')->expired()->create([
        'user_id' => User::factory()->create(['name' => 'Reformed'])->id,
    ]);

    $this->actingAs($member)
        ->get(bansPageUrl($subject))
        ->assertOk()
        ->assertSeeHtml('data-test="bans-section"')
        ->assertSeeHtml('data-test="comment-ban-'.$ban->id.'"')
        ->assertSee('Troll')
        ->assertSee('Spamming invite links')
        ->assertSee('Banned by '.$subject->owner->name)
        ->assertDontSee('Reformed')
        ->assertDontSeeLivewire('mod.issue-bans');

    Livewire::actingAs($member)
        ->test('collaborators.bans', bansSectionProps($subject))
        ->call('liftCommentBan', $ban->id)
        ->assertHasNoErrors()
        ->assertSee('Nobody is banned from commenting here.');

    expect($subject->isCommentBanned($banned))->toBeFalse();
})->with([
    'mod' => fn (): Mod => Mod::factory()->create(),
    'addon' => fn (): Addon => Addon::factory()->create(),
]);

it('shows issue bans in the section for BanFromIssues holders and not on the edit page', function (): void {
    $mod = Mod::factory()->create(['issues_enabled' => true]);
    $member = User::factory()->create();
    $mod->addCollaborator($member, [CollaboratorPermission::EditDetails, CollaboratorPermission::BanFromIssues]);
    ModIssueBan::factory()->for($mod)->for(User::factory()->create(['name' => 'Issue Spammer']), 'user')->create();

    $this->actingAs($member)
        ->get(bansPageUrl($mod))
        ->assertOk()
        ->assertSeeHtml('data-test="bans-section"')
        ->assertSeeHtml('data-test="issue-bans"')
        ->assertDontSeeHtml('data-test="comment-bans"')
        ->assertSeeLivewire('mod.issue-bans')
        ->assertSee('Issue Spammer');

    $this->actingAs($member)
        ->get('/mod/'.$mod->id.'/edit')
        ->assertOk()
        ->assertDontSeeLivewire('mod.issue-bans')
        ->assertDontSee('Issue Spammer');
});

it('lets a member holding only Ban from issues see and lift issue bans', function (): void {
    $mod = Mod::factory()->create(['issues_enabled' => true]);
    $member = User::factory()->create();
    $mod->addCollaborator($member, [CollaboratorPermission::BanFromIssues]);
    $banned = User::factory()->create(['name' => 'Issue Spammer']);
    $ban = ModIssueBan::factory()->for($mod)->for($banned, 'user')->create();

    $this->actingAs($member)
        ->get(bansPageUrl($mod))
        ->assertOk()
        ->assertSeeHtml('data-test="issue-bans"')
        ->assertDontSeeHtml('data-test="comment-bans"')
        ->assertSee('Issue Spammer');

    Livewire::actingAs($member)
        ->test('mod.issue-bans', ['modId' => $mod->id])
        ->call('unban', $ban->id)
        ->assertHasNoErrors()
        ->assertDontSee('Issue Spammer');

    expect($mod->isIssueBanned($banned))->toBeFalse();
});

it('shows issue ban end dates in the viewer\'s timezone', function (): void {
    $owner = User::factory()->create(['timezone' => 'Pacific/Auckland']);
    $mod = Mod::factory()->for($owner, 'owner')->create(['issues_enabled' => true]);
    ModIssueBan::factory()->for($mod)->create(['expires_at' => CarbonImmutable::parse('2030-01-10 12:00:00', 'UTC')]);

    Livewire::actingAs($owner)
        ->test('mod.issue-bans', ['modId' => $mod->id])
        ->assertSee('Until Fri, Jan 11, 2030');
});

it('renders nothing to a member who can manage no bans', function (): void {
    $mod = Mod::factory()->create(['issues_enabled' => true]);
    $member = User::factory()->create();
    $mod->addCollaborator($member, [CollaboratorPermission::PinComments]);
    $ban = CommentBan::factory()->for($mod, 'bannable')->create([
        'user_id' => User::factory()->create(['name' => 'Hidden Troll'])->id,
    ]);

    $this->actingAs($member)
        ->get(bansPageUrl($mod))
        ->assertOk()
        ->assertDontSeeHtml('data-test="bans-section"')
        ->assertDontSee('Hidden Troll');

    Livewire::actingAs($member)
        ->test('collaborators.bans', bansSectionProps($mod))
        ->call('liftCommentBan', $ban->id)
        ->assertForbidden();

    expect($mod->commentBans()->exists())->toBeTrue();
});

it('requires a reason when staff outside the team lift a comment ban', function (): void {
    $addon = Addon::factory()->create();
    $banned = User::factory()->create();
    $ban = CommentBan::factory()->for($addon, 'bannable')->create(['user_id' => $banned->id]);
    $moderator = User::factory()->moderator()->create();

    $component = Livewire::actingAs($moderator)
        ->test('collaborators.bans', bansSectionProps($addon))
        ->assertSeeHtml('data-test="comment-bans"')
        ->call('liftCommentBan', $ban->id)
        ->assertHasErrors(['liftReason' => 'required']);

    expect($addon->isCommentBanned($banned))->toBeTrue();

    $component->set('liftReason', 'Appeal accepted')
        ->call('liftCommentBan', $ban->id)
        ->assertHasNoErrors();

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::COMMENTING_UNBAN->value)->sole();

    expect($addon->isCommentBanned($banned))->toBeFalse()
        ->and($event->is_moderation_action)->toBeTrue()
        ->and($event->reason)->toBe('Appeal accepted');
});
