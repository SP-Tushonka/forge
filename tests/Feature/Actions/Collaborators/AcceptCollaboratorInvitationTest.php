<?php

declare(strict_types=1);

use App\Actions\Collaborators\AcceptCollaboratorInvitation;
use App\Actions\Collaborators\InviteCollaborator;
use App\Actions\Collaborators\RemoveCollaborator;
use App\Actions\Collaborators\UpdateCollaboratorPermissions;
use App\Actions\Staff\ClearModOwnership;
use App\Enums\CollaboratorPermission;
use App\Enums\TrackingEventType;
use App\Exceptions\CollaboratorActionException;
use App\Models\Collaborator;
use App\Models\CollaboratorInvitation;
use App\Models\CommentBan;
use App\Models\Mod;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Notifications\CollaboratorInvitationAnsweredNotification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    Notification::fake();

    $this->mod = Mod::factory()->create();
    $this->owner = $this->mod->owner;
    $this->invitee = User::factory()->create();

    $this->ricky = User::factory()->create();
    $this->rickyRow = Collaborator::factory()->for($this->mod, 'authorable')->for($this->ricky, 'user')
        ->withPermissions([CollaboratorPermission::ManageCollaborators, CollaboratorPermission::ManageVersions, CollaboratorPermission::PinComments])
        ->create();
});

it('trims to what the sender can grant now', function (): void {
    $invitation = resolve(InviteCollaborator::class)->execute(
        $this->mod,
        $this->invitee,
        $this->ricky,
        [CollaboratorPermission::ManageVersions, CollaboratorPermission::PinComments],
    );

    resolve(UpdateCollaboratorPermissions::class)->execute($this->mod, $this->owner, [
        ['target' => 'member', 'id' => $this->rickyRow->id, 'permission' => CollaboratorPermission::ManageVersions, 'grant' => false],
    ]);

    expect(AcceptCollaboratorInvitation::survivingPermissions($invitation->fresh()))->toBe([CollaboratorPermission::PinComments]);

    $membership = resolve(AcceptCollaboratorInvitation::class)->execute($invitation, $this->invitee);

    expect($membership->permissions())->toBe([CollaboratorPermission::PinComments])
        ->and(CollaboratorInvitation::query()->exists())->toBeFalse()
        ->and(TrackingEvent::query()->where('event_name', TrackingEventType::COLLABORATOR_ACCEPT->value)->sole()->event_data['user_id'])
        ->toBe($this->invitee->id);

    Notification::assertSentTo(
        $this->ricky,
        CollaboratorInvitationAnsweredNotification::class,
        fn (CollaboratorInvitationAnsweredNotification $notification): bool => $notification->accepted,
    );
});

it('is void once the sender cannot edit the team', function (): void {
    $invitation = resolve(InviteCollaborator::class)->execute($this->mod, $this->invitee, $this->ricky, [CollaboratorPermission::PinComments]);

    resolve(RemoveCollaborator::class)->execute($this->rickyRow, $this->owner);

    expect(AcceptCollaboratorInvitation::survivingPermissions($invitation->fresh()))->toBeEmpty()
        ->and(fn () => resolve(AcceptCollaboratorInvitation::class)->execute($invitation, $this->invitee))
        ->toThrow(CollaboratorActionException::class, 'no longer available')
        ->and(CollaboratorInvitation::query()->whereKey($invitation->id)->exists())->toBeFalse()
        ->and(Collaborator::query()->where('user_id', $this->invitee->id)->exists())->toBeFalse();
});

it('is void once the sender loses only manage collaborators', function (): void {
    $invitation = resolve(InviteCollaborator::class)->execute($this->mod, $this->invitee, $this->ricky, [CollaboratorPermission::PinComments]);

    resolve(UpdateCollaboratorPermissions::class)->execute($this->mod, $this->owner, [
        ['target' => 'member', 'id' => $this->rickyRow->id, 'permission' => CollaboratorPermission::ManageCollaborators, 'grant' => false],
    ]);

    expect($this->rickyRow->fresh()->holds(CollaboratorPermission::PinComments))->toBeTrue()
        ->and(fn () => resolve(AcceptCollaboratorInvitation::class)->execute($invitation, $this->invitee))
        ->toThrow(CollaboratorActionException::class, 'no longer available')
        ->and(CollaboratorInvitation::query()->exists())->toBeFalse()
        ->and(Collaborator::query()->where('user_id', $this->invitee->id)->exists())->toBeFalse();
});

it('is void after ownership is cleared', function (): void {
    $invitation = resolve(InviteCollaborator::class)->execute($this->mod, $this->invitee, $this->owner, [CollaboratorPermission::PinComments]);

    resolve(ClearModOwnership::class)->execute(User::factory()->admin()->create(), $this->mod->fresh(), false, 'Compromised account', 'Message');

    expect(fn () => resolve(AcceptCollaboratorInvitation::class)->execute($invitation, $this->invitee))
        ->toThrow(CollaboratorActionException::class, 'no longer available')
        ->and(CollaboratorInvitation::query()->exists())->toBeFalse()
        ->and(Collaborator::query()->where('user_id', $this->invitee->id)->exists())->toBeFalse();
});

it('refuses a second accept of the same invite', function (): void {
    $invitation = CollaboratorInvitation::factory()->for($this->mod, 'authorable')->for($this->invitee, 'user')
        ->create(['invited_by_id' => $this->owner->id]);
    $action = resolve(AcceptCollaboratorInvitation::class);

    $action->execute($invitation, $this->invitee);

    expect(fn () => $action->execute($invitation, $this->invitee))->toThrow(CollaboratorActionException::class)
        ->and(Collaborator::query()->where('user_id', $this->invitee->id)->count())->toBe(1);
});

it('makes the mod visible immediately', function (): void {
    $mod = Mod::factory()->unpublished()->create();
    $invitation = CollaboratorInvitation::factory()->for($mod, 'authorable')->for($this->invitee, 'user')
        ->create(['invited_by_id' => $mod->owner_id]);

    $this->actingAs($this->invitee);

    // Warms the invitee's cached id set before they join.
    expect(Mod::query()->whereKey($mod->id)->exists())->toBeFalse();

    resolve(AcceptCollaboratorInvitation::class)->execute($invitation, $this->invitee);

    expect(Mod::query()->whereKey($mod->id)->exists())->toBeTrue();
});

it("lifts the invitee's comment ban on that subject when they join", function (): void {
    CommentBan::factory()->for($this->mod, 'bannable')->for($this->invitee, 'user')->create();
    $elsewhere = CommentBan::factory()->for($this->invitee, 'user')->create();
    $invitation = CollaboratorInvitation::factory()->for($this->mod, 'authorable')->for($this->invitee, 'user')
        ->create(['invited_by_id' => $this->owner->id]);

    resolve(AcceptCollaboratorInvitation::class)->execute($invitation, $this->invitee);

    expect($this->mod->commentBans()->where('user_id', $this->invitee->id)->exists())->toBeFalse()
        ->and($elsewhere->fresh())->not->toBeNull();
});

it('only lets the invitee accept', function (): void {
    $invitation = CollaboratorInvitation::factory()->for($this->mod, 'authorable')->for($this->invitee, 'user')
        ->create(['invited_by_id' => $this->owner->id]);

    expect(fn () => resolve(AcceptCollaboratorInvitation::class)->execute($invitation, User::factory()->create()))
        ->toThrow(AuthorizationException::class)
        ->and(CollaboratorInvitation::query()->whereKey($invitation->id)->exists())->toBeTrue();
});

it('keeps the invite when a block relationship refuses it', function (): void {
    $invitation = CollaboratorInvitation::factory()->for($this->mod, 'authorable')->for($this->invitee, 'user')
        ->create(['invited_by_id' => $this->owner->id]);
    $this->ricky->block($this->invitee);

    expect(fn () => resolve(AcceptCollaboratorInvitation::class)->execute($invitation, $this->invitee))
        ->toThrow(CollaboratorActionException::class, "can't join")
        ->and(CollaboratorInvitation::query()->whereKey($invitation->id)->exists())->toBeTrue()
        ->and($this->mod->isCollaborator($this->invitee))->toBeFalse();
});
