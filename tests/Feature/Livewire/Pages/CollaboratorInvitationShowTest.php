<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Models\CollaboratorInvitation;
use App\Models\Mod;
use App\Models\User;
use Livewire\Livewire;

/**
 * @param  list<CollaboratorPermission>  $permissions
 */
function invitationFor(User $invitee, array $permissions): CollaboratorInvitation
{
    $owner = User::factory()->create(['name' => 'Team Owner']);
    $mod = Mod::factory()->create(['owner_id' => $owner->id, 'name' => 'Example Mod']);

    return CollaboratorInvitation::factory()
        ->for($invitee, 'user')
        ->for($owner, 'invitedBy')
        ->state(['authorable_type' => Mod::class, 'authorable_id' => $mod->id])
        ->withPermissions($permissions)
        ->create();
}

it('shows the surviving boxes in declaration order', function (): void {
    $invitee = User::factory()->create();
    $invitation = invitationFor($invitee, [CollaboratorPermission::PinComments, CollaboratorPermission::EditDetails]);

    $this->actingAs($invitee)
        ->get(route('collaborator-invitations.show', $invitation->id))
        ->assertOk()
        ->assertSee('Example Mod')
        ->assertSee('Invited by Team Owner')
        ->assertSeeInOrder(['Edit details', 'Pin comments'])
        ->assertDontSee('This invite is no longer available');
});

it('shows only the boxes the sender can still grant', function (): void {
    $invitee = User::factory()->create();
    $invitation = invitationFor($invitee, [CollaboratorPermission::EditDetails, CollaboratorPermission::PinComments]);
    $sender = $invitation->invitedBy;
    $mod = $invitation->authorable;
    $mod->update(['owner_id' => User::factory()->create()->id]);
    $mod->addCollaborator($sender, [CollaboratorPermission::ManageCollaborators, CollaboratorPermission::PinComments]);

    $this->actingAs($invitee)
        ->get(route('collaborator-invitations.show', $invitation->id))
        ->assertSee('Pin comments')
        ->assertDontSee('Edit details');
});

it('tells another user the invite is no longer available', function (): void {
    $invitation = invitationFor(User::factory()->create(), [CollaboratorPermission::EditDetails]);

    $this->actingAs(User::factory()->create())
        ->get(route('collaborator-invitations.show', $invitation->id))
        ->assertOk()
        ->assertSee('This invite is no longer available')
        ->assertDontSee('Example Mod')
        ->assertDontSee('Edit details');
});

it('tells the invitee a missing or cancelled invite is no longer available', function (): void {
    $invitee = User::factory()->create();
    $invitation = invitationFor($invitee, [CollaboratorPermission::EditDetails]);
    $invitation->delete();

    $this->actingAs($invitee)
        ->get(route('collaborator-invitations.show', $invitation->id))
        ->assertOk()
        ->assertSee('This invite is no longer available');

    $this->actingAs($invitee)
        ->get(route('collaborator-invitations.show', 999999))
        ->assertOk()
        ->assertSee('This invite is no longer available');
});

it('accepts the invite and redirects to the collaborators page', function (): void {
    $invitee = User::factory()->create();
    $invitation = invitationFor($invitee, [CollaboratorPermission::EditDetails]);
    $mod = $invitation->authorable;

    Livewire::actingAs($invitee)
        ->test('pages::collaborator-invitation.show', ['invitationId' => $invitation->id])
        ->call('accept')
        ->assertRedirect(route('mod.collaborators', ['modId' => $mod->id, 'slug' => $mod->slug]));

    expect($mod->fresh()->membershipFor($invitee))->not->toBeNull()
        ->and(CollaboratorInvitation::query()->find($invitation->id))->toBeNull();
});

it('declines the invite and redirects to notifications', function (): void {
    $invitee = User::factory()->create();
    $invitation = invitationFor($invitee, [CollaboratorPermission::EditDetails]);

    Livewire::actingAs($invitee)
        ->test('pages::collaborator-invitation.show', ['invitationId' => $invitation->id])
        ->call('decline')
        ->assertRedirect(route('notifications'));

    expect(CollaboratorInvitation::query()->find($invitation->id))->toBeNull();
});

it('tells the invitee a void invite is no longer available', function (): void {
    $invitee = User::factory()->create();
    $invitation = invitationFor($invitee, [CollaboratorPermission::EditDetails]);
    $invitation->authorable->update(['owner_id' => User::factory()->create()->id]);

    $this->actingAs($invitee)
        ->get(route('collaborator-invitations.show', $invitation->id))
        ->assertOk()
        ->assertSee('This invite is no longer available')
        ->assertDontSee('Example Mod');
});

it('ignores accept and decline from someone who is not the invitee', function (): void {
    $invitation = invitationFor(User::factory()->create(), [CollaboratorPermission::EditDetails]);
    $stranger = User::factory()->create();
    $mod = $invitation->authorable;

    Livewire::actingAs($stranger)
        ->test('pages::collaborator-invitation.show', ['invitationId' => $invitation->id])
        ->call('accept')
        ->assertNoRedirect()
        ->call('decline')
        ->assertNoRedirect();

    expect($mod->fresh()->membershipFor($stranger))->toBeNull()
        ->and(CollaboratorInvitation::query()->find($invitation->id))->not->toBeNull();
});
