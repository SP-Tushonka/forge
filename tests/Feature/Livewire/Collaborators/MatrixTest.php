<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission as P;
use App\Enums\TrackingEventType;
use App\Models\Addon;
use App\Models\Collaborator;
use App\Models\CollaboratorInvitation;
use App\Models\Mod;
use App\Models\TrackingEvent;
use App\Models\User;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/**
 * @return array{subjectType: 'mod'|'addon', subjectId: int}
 */
function matrixProps(Mod|Addon $subject): array
{
    return ['subjectType' => $subject instanceof Addon ? 'addon' : 'mod', 'subjectId' => $subject->id];
}

/**
 * The signed-off mockup's team: Ricky manages without View stats or Ban from issues, Lua is a maintainer, Mira a
 * collaborator and Dev a pending invite.
 */
beforeEach(function (): void {
    Notification::fake();

    $this->mod = Mod::factory()->create();
    $this->owner = $this->mod->owner;

    $this->ricky = User::factory()->create();
    $this->rickyRow = Collaborator::factory()->for($this->mod, 'authorable')->for($this->ricky, 'user')
        ->withPermissions(array_values(array_filter(
            P::cases(),
            fn (P $permission): bool => ! in_array($permission, [P::ViewStats, P::BanFromIssues], true),
        )))
        ->create();

    $this->lua = User::factory()->create();
    $this->luaRow = Collaborator::factory()->for($this->mod, 'authorable')->for($this->lua, 'user')
        ->withPermissions(P::maintainerPreset($this->mod))
        ->create();

    $this->mira = User::factory()->create();
    $this->miraRow = Collaborator::factory()->for($this->mod, 'authorable')->for($this->mira, 'user')
        ->withPermissions(P::collaboratorPreset())
        ->create();

    $this->dev = User::factory()->create();
    $this->devInvite = CollaboratorInvitation::factory()->for($this->mod, 'authorable')->for($this->dev, 'user')
        ->withPermissions([P::PinComments])
        ->create(['invited_by_id' => $this->owner->id]);
});

it('renders 13 rows for a mod and 7 for an addon', function (): void {
    $addon = Addon::factory()->create();

    $modHtml = Livewire::actingAs($this->owner)->test('collaborators.matrix', matrixProps($this->mod))->html();
    $addonHtml = Livewire::actingAs($addon->owner)->test('collaborators.matrix', matrixProps($addon))->html();

    expect(mb_substr_count($modHtml, 'data-test="cell-owner-'))->toBe(13)
        ->and(mb_substr_count($addonHtml, 'data-test="cell-owner-'))->toBe(7)
        ->and($addonHtml)->toContain('data-test="cell-owner-view_stats"');
});

it('labels members Manager, Maintainer or Collaborator from their boxes', function (): void {
    $labels = collect(Livewire::actingAs($this->owner)->test('collaborators.matrix', matrixProps($this->mod))->instance()->columns)
        ->pluck('label', 'key');

    expect($labels['m'.$this->rickyRow->id])->toBe('Manager')
        ->and($labels['m'.$this->luaRow->id])->toBe('Maintainer')
        ->and($labels['m'.$this->miraRow->id])->toBe('Collaborator');
});

it('locks cells per the policy', function (): void {
    $sam = User::factory()->create();
    $samRow = Collaborator::factory()->for($this->mod, 'authorable')->for($sam, 'user')
        ->withPermissions([P::ManageCollaborators, P::PinComments])
        ->create();

    $component = Livewire::actingAs($this->ricky)->test('collaborators.matrix', matrixProps($this->mod))
        ->assertSee("You don't hold this permission")
        ->assertSee("You can't change your own permissions");
    $matrix = $component->instance();
    $mira = 'm'.$this->miraRow->id;

    expect($matrix->lockedReason($mira, P::ViewStats->value))->toBe("You don't hold this permission")
        ->and($matrix->lockedReason('m'.$this->luaRow->id, P::BanFromIssues->value))->toBe("You don't hold this permission")
        ->and($matrix->lockedReason('i'.$this->devInvite->id, P::BanFromIssues->value))->toBe("You don't hold this permission")
        ->and($matrix->lockedReason('m'.$this->rickyRow->id, P::PinComments->value))->toBe("You can't change your own permissions")
        ->and($matrix->lockedReason('owner', P::EditDetails->value))->toBe('The owner holds every permission')
        ->and($matrix->lockedReason('m'.$samRow->id, P::ManageCollaborators->value))->toBe('Only the owner or staff can remove this')
        ->and($matrix->lockedReason('m'.$this->luaRow->id, P::ManageCollaborators->value))->toBeNull()
        ->and($matrix->lockedReason($mira, P::PinComments->value))->toBeNull()
        ->and($matrix->lockedReason('i'.$this->devInvite->id, P::ManageVersions->value))->toBeNull();
});

it('saves only changed cells', function (): void {
    $component = Livewire::actingAs($this->ricky)->test('collaborators.matrix', matrixProps($this->mod));

    // The owner revokes Lua's Manage versions while Ricky's page is still open.
    $this->luaRow->grants()->where('permission', P::ManageVersions->value)->delete();

    $component->set('cells.m'.$this->miraRow->id.'.'.P::EditDetails->value, true)
        ->call('save')
        ->assertHasNoErrors();

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::COLLABORATOR_PERMISSIONS->value)->sole();

    expect($this->luaRow->fresh()->holds(P::ManageVersions))->toBeFalse()
        ->and($this->miraRow->fresh()->holds(P::EditDetails))->toBeTrue()
        ->and($event->event_data['user_id'])->toBe($this->mira->id)
        ->and($event->event_data['granted'])->toBe([P::EditDetails->value])
        ->and($event->event_data['revoked'])->toBe([])
        ->and($component->get('original')['m'.$this->luaRow->id][P::ManageVersions->value])->toBeFalse();
});

it('shows the manage warning naming the member when ticked', function (): void {
    Livewire::actingAs($this->ricky)
        ->test('collaborators.matrix', matrixProps($this->mod))
        ->assertDontSeeHtml('data-test="manage-warning"')
        ->set('cells.m'.$this->luaRow->id.'.'.P::ManageCollaborators->value, true)
        ->assertSeeHtml('data-test="manage-warning"')
        ->assertSee(sprintf('Giving %s Manage collaborators', $this->lua->name))
        ->assertSee(sprintf('Only %s or staff can take it away again.', $this->owner->name));
});

it('requires the staff panel fields for staff outside the team', function (): void {
    $staff = User::factory()->moderator()->create();
    $cell = 'cells.m'.$this->miraRow->id.'.'.P::EditDetails->value;

    Livewire::actingAs($this->owner)
        ->test('collaborators.matrix', matrixProps($this->mod))
        ->assertDontSeeHtml('data-test="staff-panel"');

    $component = Livewire::actingAs($staff)
        ->test('collaborators.matrix', matrixProps($this->mod))
        ->assertSeeHtml('data-test="staff-panel"')
        ->set($cell, true)
        ->call('save')
        ->assertHasErrors(['moderationReason' => 'required', 'moderationUserMessage' => 'required']);

    expect($this->miraRow->fresh()->holds(P::EditDetails))->toBeFalse();

    $component->set('moderationReason', 'Settling a team dispute')
        ->set('moderationUserMessage', 'Mira can edit the details again.')
        ->call('save')
        ->assertHasNoErrors();

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::COLLABORATOR_PERMISSIONS->value)->sole();

    expect($this->miraRow->fresh()->holds(P::EditDetails))->toBeTrue()
        ->and($event->is_moderation_action)->toBeTrue()
        ->and($event->reason)->toBe('Settling a team dispute');
});

it('keeps the staff panel optional for a staff manager and the refused cell staged', function (): void {
    $staff = User::factory()->moderator()->create();
    Collaborator::factory()->for($this->mod, 'authorable')->for($staff, 'user')
        ->withPermissions([P::ManageCollaborators, P::EditDetails])
        ->create();
    $mira = 'cells.m'.$this->miraRow->id.'.';

    $component = Livewire::actingAs($staff)
        ->test('collaborators.matrix', matrixProps($this->mod))
        ->assertSeeHtml('data-test="staff-panel"')
        ->assertSee('Only needed when you change permissions')
        ->assertDontSeeHtml('!$wire.moderationReason.trim() || !$wire.moderationUserMessage.trim()')
        ->set($mira.P::EditDetails->value, true)
        ->call('save')
        ->assertHasNoErrors();

    expect($this->miraRow->fresh()->holds(P::EditDetails))->toBeTrue();

    $component->set($mira.P::ViewStats->value, true)
        ->call('save')
        ->assertHasErrors('cells')
        ->assertSee('Nothing was saved')
        ->assertSee('Staff changes to a team need a reason and a message to the user.')
        ->assertSet($mira.P::ViewStats->value, true);

    expect($this->miraRow->fresh()->holds(P::ViewStats))->toBeFalse();

    $component->set('moderationReason', 'Restoring stats access')
        ->set('moderationUserMessage', 'Mira can see the stats again.')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDontSee('Nothing was saved');

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::COLLABORATOR_PERMISSIONS->value)
        ->where('is_moderation_action', true)
        ->sole();

    expect($this->miraRow->fresh()->holds(P::ViewStats))->toBeTrue()
        ->and($event->reason)->toBe('Restoring stats access')
        ->and($event->event_data['granted'])->toBe([P::ViewStats->value]);
});

it('keeps a refused save on the page until the next save', function (): void {
    $mira = 'cells.m'.$this->miraRow->id.'.';

    Livewire::actingAs($this->ricky)
        ->test('collaborators.matrix', matrixProps($this->mod))
        ->set($mira.P::ViewStats->value, true)
        ->set($mira.P::EditDetails->value, true)
        ->call('save')
        ->assertSee('Nothing was saved')
        ->set($mira.P::ManageCollaborators->value, true)
        ->assertSee('Nothing was saved')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDontSee('Nothing was saved');

    expect($this->miraRow->fresh()->holds(P::EditDetails))->toBeTrue()
        ->and($this->miraRow->fresh()->holds(P::ViewStats))->toBeFalse();
});

it('is read-only for a member without manage collaborators', function (): void {
    Livewire::actingAs($this->mira)
        ->test('collaborators.matrix', matrixProps($this->mod))
        ->assertSeeHtml('data-test="cell-m'.$this->miraRow->id.'-'.P::PinComments->value.'"')
        ->assertDontSeeHtml('data-test="save"')
        ->assertDontSeeHtml('data-test="invite-open"')
        ->assertDontSeeHtml('wire:model="cells.')
        ->assertDontSeeHtml('wire:click="remove(')
        ->assertSeeHtml('wire:click="leave"')
        ->call('leave')
        ->assertRedirect(route('dashboard'));

    expect($this->miraRow->fresh())->toBeNull();
});

/**
 * The maintainer boxes Ricky may grant: he holds neither View stats nor Ban from issues.
 *
 * @return list<string>
 */
function rickyMaintainerBoxes(Mod $mod): array
{
    return array_values(array_diff(
        array_map(fn (P $permission): string => $permission->value, P::maintainerPreset($mod)),
        [P::ViewStats->value, P::BanFromIssues->value],
    ));
}

it('ticks the maintainer boxes the viewer can grant by default', function (): void {
    $boxes = Livewire::actingAs($this->ricky)->test('collaborators.matrix', matrixProps($this->mod))->get('inviteBoxes');

    expect($boxes)->toEqualCanonicalizing(rickyMaintainerBoxes($this->mod));
});

it('re-ticks the grid from the shortcuts', function (): void {
    $component = Livewire::actingAs($this->ricky)->test('collaborators.matrix', matrixProps($this->mod))
        ->call('presetInvite', 'collaborator');

    expect($component->get('inviteBoxes'))->toEqualCanonicalizing([P::PinComments->value, P::ModerateComments->value]);

    $component->call('presetInvite', 'maintainer');

    expect($component->get('inviteBoxes'))->toEqualCanonicalizing(rickyMaintainerBoxes($this->mod));
});

it('invites with exactly the ticked boxes, manage collaborators included', function (): void {
    $invitee = User::factory()->create();

    $component = Livewire::actingAs($this->ricky)
        ->test('collaborators.matrix', matrixProps($this->mod))
        ->dispatch('updateAuthorIds', ids: [$invitee->id])
        ->set('inviteBoxes', [P::PinComments->value, P::ManageCollaborators->value])
        ->call('sendInvite')
        ->assertHasNoErrors()
        ->assertSet('inviteeId', null);

    $invitation = CollaboratorInvitation::query()->where('user_id', $invitee->id)->sole();

    expect($invitation->permissions->all())->toEqualCanonicalizing([P::PinComments, P::ManageCollaborators])
        ->and($component->get('inviteBoxes'))->toEqualCanonicalizing(rickyMaintainerBoxes($this->mod));
});

it('refuses boxes the viewer cannot grant, unknown boxes and an empty offer', function (): void {
    $invitee = User::factory()->create();
    $component = Livewire::actingAs($this->ricky)
        ->test('collaborators.matrix', matrixProps($this->mod))
        ->dispatch('updateAuthorIds', ids: [$invitee->id]);

    $component->set('inviteBoxes', [P::ViewStats->value])->call('sendInvite')->assertHasNoErrors();
    $component->set('inviteBoxes', ['nope'])->call('sendInvite')->assertHasErrors('inviteBoxes.0');
    $component->set('inviteBoxes', [])->call('sendInvite');

    expect(CollaboratorInvitation::query()->where('user_id', $invitee->id)->exists())->toBeFalse();
});

it('locks the boxes the viewer cannot grant', function (): void {
    $html = Livewire::actingAs($this->ricky)->test('collaborators.matrix', matrixProps($this->mod))->html();
    $box = fn (P $permission): ?Element => HTMLDocument::createFromString($html, LIBXML_NOERROR)
        ->querySelector('[data-test="invite-box-'.$permission->value.'"]');

    expect($box(P::ViewStats)?->hasAttribute('disabled'))->toBeTrue()
        ->and($box(P::ManageVersions)?->hasAttribute('disabled'))->toBeFalse()
        ->and(mb_substr_count($html, e("(You don't hold this permission)")))->toBe(2);
});

it('names the invite grid for screen readers', function (): void {
    $document = HTMLDocument::createFromString(
        Livewire::actingAs($this->ricky)->test('collaborators.matrix', matrixProps($this->mod))->html(),
        LIBXML_NOERROR,
    );

    expect($document->querySelector('[aria-labelledby="invite-boxes-label"]'))->not->toBeNull()
        ->and(mb_trim((string) $document->getElementById('invite-boxes-label')?->textContent))->toBe('Permissions to offer');
});

it('offers only the addon boxes on an addon', function (): void {
    $addon = Addon::factory()->create();

    Livewire::actingAs($addon->owner)->test('collaborators.matrix', matrixProps($addon))
        ->assertSeeHtml('data-test="invite-box-edit_details"')
        ->assertSeeHtml('data-test="invite-box-ban_from_comments"')
        ->assertSeeHtml('data-test="invite-box-manage_collaborators"')
        ->assertDontSeeHtml('data-test="invite-box-manage_addons"')
        ->assertDontSeeHtml('data-test="invite-box-triage_issues"');
});

it('disables invite once the team is full and still refuses a forced send', function (): void {
    $render = fn () => Livewire::actingAs($this->owner)->test('collaborators.matrix', matrixProps($this->mod));
    $inviteButton = fn (string $html): ?Element => HTMLDocument::createFromString($html, LIBXML_NOERROR)
        ->querySelector('[data-test="invite-open"]');

    expect($inviteButton($render()->html())?->hasAttribute('disabled'))->toBeFalse();

    Collaborator::factory()->count(6)->for($this->mod, 'authorable')->create();
    $invitee = User::factory()->create();

    $full = $render()->assertSee('This team is full: 10 of 10 places used.');

    expect($inviteButton($full->html())?->hasAttribute('disabled'))->toBeTrue();

    $full->dispatch('updateAuthorIds', ids: [$invitee->id])->call('sendInvite');

    expect(CollaboratorInvitation::query()->where('user_id', $invitee->id)->exists())->toBeFalse();
});

it('removes a member and cancels an invite', function (): void {
    Livewire::actingAs($this->owner)
        ->test('collaborators.matrix', matrixProps($this->mod))
        ->call('remove', $this->miraRow->id)
        ->call('cancelInvite', $this->devInvite->id)
        ->assertHasNoErrors()
        ->assertDontSeeHtml('data-test="cell-m'.$this->miraRow->id.'-')
        ->assertDontSeeHtml('data-test="cell-i'.$this->devInvite->id.'-');

    expect($this->miraRow->fresh())->toBeNull()
        ->and($this->devInvite->fresh())->toBeNull();
});

it('drops the picked invitee once the team changes', function (): void {
    $invitee = User::factory()->create();

    Livewire::actingAs($this->owner)
        ->test('collaborators.matrix', matrixProps($this->mod))
        ->dispatch('updateAuthorIds', ids: [$invitee->id])
        ->assertSet('inviteeId', $invitee->id)
        ->call('remove', $this->miraRow->id)
        ->assertSet('inviteeId', null)
        ->call('sendInvite')
        ->assertHasErrors(['inviteeId' => 'required']);

    expect(CollaboratorInvitation::query()->where('user_id', $invitee->id)->exists())->toBeFalse();
});

it('drops the picked invitee when someone else changes the team', function (): void {
    $invitee = User::factory()->create();

    $component = Livewire::actingAs($this->owner)
        ->test('collaborators.matrix', matrixProps($this->mod))
        ->dispatch('updateAuthorIds', ids: [$invitee->id])
        ->assertSet('inviteeId', $invitee->id);

    $this->luaRow->delete();

    $component->call('sendInvite')
        ->assertHasErrors(['inviteeId' => 'required'])
        ->assertSet('inviteeId', null);

    expect(CollaboratorInvitation::query()->where('user_id', $invitee->id)->exists())->toBeFalse();
});

it('403s for a stranger and a pending invitee', function (): void {
    $url = route('mod.collaborators', ['modId' => $this->mod->id, 'slug' => $this->mod->slug]);

    $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
    $this->actingAs($this->dev)->get($url)->assertForbidden();
    $this->actingAs($this->mira)->get($url)->assertOk();

    Livewire::actingAs($this->dev)->test('collaborators.matrix', matrixProps($this->mod))->assertForbidden();
});

it('serves the addon page and redirects to the canonical slug', function (): void {
    $addon = Addon::factory()->create();

    $this->actingAs($addon->owner)
        ->get(route('addon.collaborators', ['addonId' => $addon->id, 'slug' => $addon->slug]))
        ->assertOk()
        ->assertSeeHtml('data-test="matrix"');

    $this->actingAs($this->owner)
        ->get(route('mod.collaborators', ['modId' => $this->mod->id, 'slug' => 'wrong-slug']))
        ->assertRedirect(route('mod.collaborators', ['modId' => $this->mod->id, 'slug' => $this->mod->slug]));
});
