<?php

declare(strict_types=1);

use App\Actions\Collaborators\CancelCollaboratorInvitation;
use App\Enums\CollaboratorPermission;
use App\Enums\TrackingEventType;
use App\Exceptions\CollaboratorActionException;
use App\Models\CollaboratorInvitation;
use App\Models\Message;
use App\Models\Mod;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Support\DataTransferObjects\StaffModeration;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    Notification::fake();

    $this->mod = Mod::factory()->create();
    $this->owner = $this->mod->owner;
    $this->invitee = User::factory()->create();
    $this->invitation = CollaboratorInvitation::factory()->for($this->mod, 'authorable')->for($this->invitee, 'user')
        ->create(['invited_by_id' => $this->owner->id]);
});

it('lets a manager cancel a pending invite', function (): void {
    $manager = User::factory()->create();
    $this->mod->addCollaborator($manager, [CollaboratorPermission::ManageCollaborators]);

    resolve(CancelCollaboratorInvitation::class)->execute($this->invitation, $manager);

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::COLLABORATOR_CANCEL->value)->sole();

    expect(CollaboratorInvitation::query()->exists())->toBeFalse()
        ->and($event->is_moderation_action)->toBeFalse()
        ->and($event->reason)->toBeNull()
        ->and($event->event_data['user_id'])->toBe($this->invitee->id);
});

it('refuses a member without manage collaborators', function (): void {
    $member = User::factory()->create();
    $this->mod->addCollaborator($member, [CollaboratorPermission::PinComments]);

    expect(fn () => resolve(CancelCollaboratorInvitation::class)->execute($this->invitation, $member))
        ->toThrow(AuthorizationException::class)
        ->and(CollaboratorInvitation::query()->whereKey($this->invitation->id)->exists())->toBeTrue();
});

it('requires a staff reason and messages the owner and the invitee', function (): void {
    $staff = User::factory()->moderator()->create();
    $action = resolve(CancelCollaboratorInvitation::class);

    expect(fn () => $action->execute($this->invitation, $staff))->toThrow(CollaboratorActionException::class)
        ->and(CollaboratorInvitation::query()->whereKey($this->invitation->id)->exists())->toBeTrue();

    $action->execute($this->invitation, $staff, new StaffModeration('Invite sent by a compromised account', 'We cancelled this invite.'));

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::COLLABORATOR_CANCEL->value)->sole();
    $recipients = Message::query()->with(['conversation.user1', 'conversation.user2'])->get()
        ->map(fn (Message $message): ?int => $message->conversation->moderatorChatUser()?->id)
        ->all();

    expect(CollaboratorInvitation::query()->exists())->toBeFalse()
        ->and($event->is_moderation_action)->toBeTrue()
        ->and($event->reason)->toBe('Invite sent by a compromised account')
        ->and($recipients)->toEqualCanonicalizing([$this->owner->id, $this->invitee->id]);
});
