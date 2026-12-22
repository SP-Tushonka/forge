<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission as P;
use App\Models\Addon;
use App\Models\Collaborator;
use App\Models\CollaboratorInvitation;
use App\Models\Mod;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;

function teamCan(User $user, string $ability, mixed ...$arguments): bool
{
    return Gate::forUser($user)->allows($ability, [Collaborator::class, ...$arguments]);
}

beforeEach(function (): void {
    Queue::fake();

    $this->mod = Mod::factory()->create();
    $this->owner = $this->mod->owner;
    $this->moderator = User::factory()->moderator()->create();
    $this->admin = User::factory()->admin()->create();
    $this->stranger = User::factory()->create();
    $this->invitee = User::factory()->create();

    $this->manager = User::factory()->create();
    $this->managerRow = Collaborator::factory()->for($this->mod, 'authorable')->for($this->manager, 'user')
        ->withPermissions([P::ManageCollaborators, P::PinComments, P::EditDetails])->create();

    $this->member = User::factory()->create();
    $this->memberRow = Collaborator::factory()->for($this->mod, 'authorable')->for($this->member, 'user')
        ->withPermissions([P::PinComments, P::ViewStats, P::ModerateComments])->create();

    $this->invitation = CollaboratorInvitation::factory()->for($this->mod, 'authorable')->for($this->invitee, 'user')->create();
});

it('lets a manager tick only boxes they hold', function (): void {
    expect(teamCan($this->manager, 'changePermission', $this->memberRow, P::ViewStats, true))->toBeFalse()
        ->and(teamCan($this->manager, 'changePermission', $this->memberRow, P::PinComments, true))->toBeTrue()
        ->and(teamCan($this->manager, 'grant', $this->mod, P::ViewStats))->toBeFalse()
        ->and(teamCan($this->manager, 'grant', $this->mod, P::EditDetails))->toBeTrue()
        ->and(teamCan($this->manager, 'changePermission', $this->invitation, P::ViewStats, true))->toBeFalse()
        ->and(teamCan($this->manager, 'changePermission', $this->invitation, P::PinComments, true))->toBeTrue()
        ->and(teamCan($this->owner, 'changePermission', $this->memberRow, P::ViewStats, true))->toBeTrue()
        ->and(teamCan($this->moderator, 'changePermission', $this->memberRow, P::ViewStats, true))->toBeTrue()
        ->and(teamCan($this->admin, 'changePermission', $this->memberRow, P::ViewStats, true))->toBeTrue();
});

it('lets any manager grant manage collaborators but only owner or staff revoke it', function (): void {
    expect(teamCan($this->manager, 'changePermission', $this->memberRow, P::ManageCollaborators, true))->toBeTrue()
        ->and(teamCan($this->manager, 'changePermission', $this->memberRow, P::ManageCollaborators, false))->toBeFalse()
        ->and(teamCan($this->owner, 'changePermission', $this->managerRow, P::ManageCollaborators, false))->toBeTrue()
        ->and(teamCan($this->moderator, 'changePermission', $this->managerRow, P::ManageCollaborators, false))->toBeTrue()
        ->and(teamCan($this->admin, 'changePermission', $this->managerRow, P::ManageCollaborators, false))->toBeTrue();
});

it('locks a manager out of their own column', function (): void {
    expect(teamCan($this->manager, 'changePermission', $this->managerRow, P::PinComments, false))->toBeFalse()
        ->and(teamCan($this->manager, 'changePermission', $this->managerRow, P::PinComments, true))->toBeFalse()
        ->and(teamCan($this->owner, 'changePermission', $this->managerRow, P::PinComments, false))->toBeTrue();
});

it('locks a pending invitee out of their own pending column', function (): void {
    expect(teamCan($this->invitee, 'changePermission', $this->invitation, P::PinComments, true))->toBeFalse();
});

it("lets a manager change another manager's non-manage boxes", function (): void {
    $other = User::factory()->create();
    $otherRow = Collaborator::factory()->for($this->mod, 'authorable')->for($other, 'user')
        ->withPermissions([P::ManageCollaborators, P::PinComments])->create();

    expect(teamCan($this->manager, 'changePermission', $otherRow, P::PinComments, false))->toBeTrue()
        ->and(teamCan($this->manager, 'changePermission', $otherRow, P::EditDetails, true))->toBeTrue()
        ->and(teamCan($this->manager, 'changePermission', $otherRow, P::ManageCollaborators, false))->toBeFalse();
});

it('only lets owner or staff remove a manager', function (): void {
    $other = User::factory()->create();
    $otherRow = Collaborator::factory()->for($this->mod, 'authorable')->for($other, 'user')
        ->withPermissions([P::ManageCollaborators])->create();

    expect(teamCan($this->manager, 'remove', $otherRow))->toBeFalse()
        ->and(teamCan($this->owner, 'remove', $otherRow))->toBeTrue()
        ->and(teamCan($this->moderator, 'remove', $otherRow))->toBeTrue()
        ->and(teamCan($this->admin, 'remove', $otherRow))->toBeTrue()
        ->and(teamCan($this->owner, 'remove', $this->managerRow))->toBeTrue()
        ->and(teamCan($this->manager, 'remove', $this->managerRow))->toBeFalse()
        ->and(teamCan($this->member, 'remove', $otherRow))->toBeFalse();
});

it('lets a manager remove a non-manager holding boxes the manager lacks', function (): void {
    expect(teamCan($this->manager, 'remove', $this->memberRow))->toBeTrue()
        ->and(teamCan($this->member, 'remove', $this->memberRow))->toBeFalse();
});

it('lets a manager cancel an invitation', function (): void {
    expect(teamCan($this->manager, 'cancel', $this->invitation))->toBeTrue()
        ->and(teamCan($this->owner, 'cancel', $this->invitation))->toBeTrue()
        ->and(teamCan($this->moderator, 'cancel', $this->invitation))->toBeTrue()
        ->and(teamCan($this->member, 'cancel', $this->invitation))->toBeFalse();
});

it('leaves an ownerless mod to staff only', function (): void {
    $this->mod->update(['owner_id' => null]);
    $this->mod->refresh();

    expect(teamCan($this->manager, 'manageTeam', $this->mod))->toBeFalse()
        ->and(teamCan($this->manager, 'grant', $this->mod, P::PinComments))->toBeFalse()
        ->and(teamCan($this->manager, 'remove', $this->memberRow))->toBeFalse()
        ->and(teamCan($this->manager, 'cancel', $this->invitation))->toBeFalse()
        ->and(teamCan($this->manager, 'viewTeam', $this->mod))->toBeTrue()
        ->and(teamCan($this->moderator, 'manageTeam', $this->mod))->toBeTrue()
        ->and(teamCan($this->admin, 'remove', $this->memberRow))->toBeTrue();
});

it('lets members and staff view the team, and nobody else', function (): void {
    expect(teamCan($this->owner, 'viewTeam', $this->mod))->toBeTrue()
        ->and(teamCan($this->member, 'viewTeam', $this->mod))->toBeTrue()
        ->and(teamCan($this->moderator, 'viewTeam', $this->mod))->toBeTrue()
        ->and(teamCan($this->stranger, 'viewTeam', $this->mod))->toBeFalse()
        ->and(teamCan($this->member, 'manageTeam', $this->mod))->toBeFalse();
});

it('treats a pending invitee and a stranger alike', function (): void {
    expect(teamCan($this->invitee, 'viewTeam', $this->mod))->toBeFalse()
        ->and(teamCan($this->invitee, 'manageTeam', $this->mod))->toBeFalse()
        ->and(teamCan($this->invitee, 'grant', $this->mod, P::PinComments))->toBeFalse()
        ->and(teamCan($this->invitee, 'changePermission', $this->memberRow, P::PinComments, true))->toBeFalse()
        ->and(teamCan($this->invitee, 'remove', $this->memberRow))->toBeFalse()
        ->and(teamCan($this->invitee, 'cancel', $this->invitation))->toBeFalse()
        ->and(teamCan($this->invitee, 'leave', $this->memberRow))->toBeFalse()
        ->and(teamCan($this->stranger, 'viewTeam', $this->mod))->toBeFalse()
        ->and(teamCan($this->stranger, 'manageTeam', $this->mod))->toBeFalse()
        ->and(teamCan($this->stranger, 'grant', $this->mod, P::PinComments))->toBeFalse()
        ->and(teamCan($this->stranger, 'changePermission', $this->memberRow, P::PinComments, true))->toBeFalse()
        ->and(teamCan($this->stranger, 'remove', $this->memberRow))->toBeFalse()
        ->and(teamCan($this->stranger, 'cancel', $this->invitation))->toBeFalse()
        ->and(teamCan($this->stranger, 'leave', $this->memberRow))->toBeFalse();
});

it('refuses boxes that do not apply to addons', function (): void {
    $addon = Addon::factory()->create(['owner_id' => $this->owner->id]);

    expect(teamCan($this->owner, 'grant', $addon, P::TriageIssues))->toBeFalse()
        ->and(teamCan($this->moderator, 'grant', $addon, P::ManageAddons))->toBeFalse()
        ->and(teamCan($this->owner, 'grant', $addon, P::PinComments))->toBeTrue();
});

it('lets members leave, including managers, but never the owner', function (): void {
    expect(teamCan($this->member, 'leave', $this->memberRow))->toBeTrue()
        ->and(teamCan($this->manager, 'leave', $this->managerRow))->toBeTrue()
        ->and(teamCan($this->owner, 'leave', $this->memberRow))->toBeFalse()
        ->and(teamCan($this->manager, 'leave', $this->memberRow))->toBeFalse();
});

it('lets only the invitee respond', function (): void {
    expect(teamCan($this->invitee, 'respond', $this->invitation))->toBeTrue()
        ->and(teamCan($this->owner, 'respond', $this->invitation))->toBeFalse()
        ->and(teamCan($this->moderator, 'respond', $this->invitation))->toBeFalse()
        ->and(teamCan($this->stranger, 'respond', $this->invitation))->toBeFalse();
});

it('requires a verified email for every ability', function (): void {
    $this->owner->forceFill(['email_verified_at' => null])->save();
    $this->invitee->forceFill(['email_verified_at' => null])->save();
    $this->member->forceFill(['email_verified_at' => null])->save();

    expect(teamCan($this->owner->refresh(), 'viewTeam', $this->mod))->toBeFalse()
        ->and(teamCan($this->owner, 'manageTeam', $this->mod))->toBeFalse()
        ->and(teamCan($this->owner, 'grant', $this->mod, P::PinComments))->toBeFalse()
        ->and(teamCan($this->owner, 'cancel', $this->invitation))->toBeFalse()
        ->and(teamCan($this->invitee->refresh(), 'respond', $this->invitation))->toBeFalse()
        ->and(teamCan($this->member->refresh(), 'leave', $this->memberRow))->toBeFalse();
});
