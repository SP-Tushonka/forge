<?php

declare(strict_types=1);

use App\Actions\Collaborators\RemoveCollaborator;
use App\Enums\CollaboratorMembershipChange;
use App\Enums\CollaboratorPermission;
use App\Enums\TrackingEventType;
use App\Jobs\PostModerationActionToDiscord;
use App\Models\Collaborator;
use App\Models\CollaboratorGrant;
use App\Models\Mod;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Notifications\CollaboratorMembershipChangedNotification;
use App\Support\DataTransferObjects\StaffModeration;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    Notification::fake();

    $this->mod = Mod::factory()->create();
    $this->owner = $this->mod->owner;
    $this->member = User::factory()->create();
    $this->membership = Collaborator::factory()->for($this->mod, 'authorable')->for($this->member, 'user')
        ->withPermissions([CollaboratorPermission::PinComments])
        ->create();
});

it('removes the member and notifies them by mail and on site', function (): void {
    resolve(RemoveCollaborator::class)->execute($this->membership, $this->owner);

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::COLLABORATOR_REMOVE->value)->sole();

    expect($this->mod->isCollaborator($this->member))->toBeFalse()
        ->and(CollaboratorGrant::query()->exists())->toBeFalse()
        ->and($event->is_moderation_action)->toBeFalse()
        ->and($event->event_data['user_id'])->toBe($this->member->id);

    Notification::assertSentTo(
        $this->member,
        CollaboratorMembershipChangedNotification::class,
        fn (CollaboratorMembershipChangedNotification $notification, array $channels): bool => $notification->change === CollaboratorMembershipChange::Removed
            && $channels === ['database', 'mail'],
    );
});

it('only lets the owner or staff remove a manager', function (): void {
    $manager = User::factory()->create();
    $this->mod->addCollaborator($manager, [CollaboratorPermission::ManageCollaborators]);
    $otherManager = User::factory()->create();
    $otherRow = $this->mod->addCollaborator($otherManager, [CollaboratorPermission::ManageCollaborators]);

    expect(fn () => resolve(RemoveCollaborator::class)->execute($otherRow, $manager))->toThrow(AuthorizationException::class)
        ->and($this->mod->isCollaborator($otherManager))->toBeTrue();
});

it('builds a staff Discord embed naming the mod and the removed user', function (): void {
    $staff = User::factory()->moderator()->create();

    resolve(RemoveCollaborator::class)->execute($this->membership, $staff, new StaffModeration('Abusing the comment tools', 'You were removed from the team.'));

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::COLLABORATOR_REMOVE->value)->sole();
    $fields = collect(PostModerationActionToDiscord::forEvent($event, $this->mod)->payload['embeds'][0]['fields'])->pluck('value', 'name');

    expect($event->is_moderation_action)->toBeTrue()
        ->and($event->event_data['user_id'])->toBe($this->member->id)
        ->and($fields['Target'])->toContain($this->mod->getTrackingUrl())
        ->and($fields['User'])->toContain($this->member->profile_url)
        ->and($fields['Reason'])->toBe('Abusing the comment tools');
});
