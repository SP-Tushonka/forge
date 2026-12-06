<?php

declare(strict_types=1);

use App\Actions\Collaborators\InviteCollaborator;
use App\Enums\CollaboratorPermission;
use App\Enums\TrackingEventType;
use App\Exceptions\CollaboratorActionException;
use App\Models\Collaborator;
use App\Models\CollaboratorInvitation;
use App\Models\Mod;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Notifications\CollaboratorInvitationNotification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    Notification::fake();

    $this->mod = Mod::factory()->create();
    $this->owner = $this->mod->owner;
});

it('creates the invite, notifies the invitee and records it', function (): void {
    $invitee = User::factory()->create();

    $invitation = resolve(InviteCollaborator::class)->execute(
        $this->mod,
        $invitee,
        $this->owner,
        [CollaboratorPermission::PinComments, CollaboratorPermission::EditDetails, CollaboratorPermission::PinComments],
    );

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::COLLABORATOR_INVITE->value)->sole();

    expect($invitation->fresh()->permissions->all())->toBe([CollaboratorPermission::EditDetails, CollaboratorPermission::PinComments])
        ->and($invitation->invited_by_id)->toBe($this->owner->id)
        ->and($this->mod->isCollaborator($invitee))->toBeFalse()
        ->and($event->is_moderation_action)->toBeFalse()
        ->and($event->event_data['user_id'])->toBe($invitee->id);

    Notification::assertSentTo($invitee, CollaboratorInvitationNotification::class);
});

it('refuses the owner, members, invitees, system users, blocked users and the 11th seat', function (): void {
    $member = User::factory()->create();
    $this->mod->addCollaborator($member, [CollaboratorPermission::PinComments]);

    $invited = User::factory()->create();
    CollaboratorInvitation::factory()->for($this->mod, 'authorable')->for($invited, 'user')->create();

    $blocked = User::factory()->create();
    $member->block($blocked);

    $systemUser = User::moderatorAccount();

    $invite = fn (User $user): Closure => fn (): CollaboratorInvitation => resolve(InviteCollaborator::class)
        ->execute($this->mod, $user, $this->owner, [CollaboratorPermission::PinComments]);

    expect($invite($this->owner))->toThrow(CollaboratorActionException::class, 'The owner is already on the team')
        ->and($invite($member))->toThrow(CollaboratorActionException::class, 'is already on the team')
        ->and($invite($invited))->toThrow(CollaboratorActionException::class, 'already has a pending invite')
        ->and($invite($systemUser))->toThrow(CollaboratorActionException::class, "This account can't be invited")
        ->and($invite($blocked))->toThrow(CollaboratorActionException::class, "can't be invited to this team");

    // One member and one invite so far: eight more fill the ten seats.
    Collaborator::factory()->count(8)->for($this->mod, 'authorable')->create();

    expect($invite(User::factory()->create()))->toThrow(CollaboratorActionException::class, 'This team is full');
});

it('refuses a block relationship in either direction with the owner or a member', function (): void {
    $member = User::factory()->create();
    $this->mod->addCollaborator($member, [CollaboratorPermission::PinComments]);

    $blockedByOwner = User::factory()->create();
    $this->owner->block($blockedByOwner);

    $blocksMember = User::factory()->create();
    $blocksMember->block($member);

    $invite = fn (User $user): Closure => fn (): CollaboratorInvitation => resolve(InviteCollaborator::class)
        ->execute($this->mod, $user, $this->owner, [CollaboratorPermission::PinComments]);

    expect($invite($blockedByOwner))->toThrow(CollaboratorActionException::class, "can't be invited to this team")
        ->and($invite($blocksMember))->toThrow(CollaboratorActionException::class, "can't be invited to this team")
        ->and(CollaboratorInvitation::query()->exists())->toBeFalse();
});

it('refuses a box the sender does not hold', function (): void {
    $manager = User::factory()->create();
    $this->mod->addCollaborator($manager, [CollaboratorPermission::ManageCollaborators, CollaboratorPermission::PinComments]);

    expect(fn (): CollaboratorInvitation => resolve(InviteCollaborator::class)->execute(
        $this->mod,
        User::factory()->create(),
        $manager,
        [CollaboratorPermission::PinComments, CollaboratorPermission::ViewStats],
    ))->toThrow(AuthorizationException::class)
        ->and(CollaboratorInvitation::query()->exists())->toBeFalse();
});

it('refuses a member without manage collaborators', function (): void {
    $member = User::factory()->create();
    $this->mod->addCollaborator($member, [CollaboratorPermission::PinComments]);

    expect(fn (): CollaboratorInvitation => resolve(InviteCollaborator::class)
        ->execute($this->mod, User::factory()->create(), $member, [CollaboratorPermission::PinComments]))
        ->toThrow(AuthorizationException::class);
});
