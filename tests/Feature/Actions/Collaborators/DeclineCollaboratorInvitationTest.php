<?php

declare(strict_types=1);

use App\Actions\Collaborators\DeclineCollaboratorInvitation;
use App\Enums\TrackingEventType;
use App\Models\CollaboratorInvitation;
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
    $this->invitation = CollaboratorInvitation::factory()->for($this->mod, 'authorable')->for($this->invitee, 'user')
        ->create(['invited_by_id' => $this->owner->id]);
});

it('deletes the invite and notifies the inviter on site only', function (): void {
    resolve(DeclineCollaboratorInvitation::class)->execute($this->invitation, $this->invitee);

    expect(CollaboratorInvitation::query()->exists())->toBeFalse()
        ->and($this->mod->isCollaborator($this->invitee))->toBeFalse()
        ->and(TrackingEvent::query()->where('event_name', TrackingEventType::COLLABORATOR_DECLINE->value)->sole()->event_data['user_id'])
        ->toBe($this->invitee->id);

    Notification::assertSentTo(
        $this->owner,
        CollaboratorInvitationAnsweredNotification::class,
        fn (CollaboratorInvitationAnsweredNotification $notification, array $channels): bool => ! $notification->accepted && $channels === ['database'],
    );
});

it('only lets the invitee decline', function (): void {
    expect(fn () => resolve(DeclineCollaboratorInvitation::class)->execute($this->invitation, $this->owner))
        ->toThrow(AuthorizationException::class)
        ->and(CollaboratorInvitation::query()->whereKey($this->invitation->id)->exists())->toBeTrue();
});
