<?php

declare(strict_types=1);

use App\Actions\Collaborators\UpdateCollaboratorPermissions;
use App\Enums\CollaboratorPermission;
use App\Enums\TrackingEventType;
use App\Exceptions\CollaboratorActionException;
use App\Models\Collaborator;
use App\Models\CollaboratorInvitation;
use App\Models\Message;
use App\Models\Mod;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Notifications\CollaboratorMembershipChangedNotification;
use App\Support\DataTransferObjects\StaffModeration;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;

/**
 * @return array{target: 'member', id: int, permission: CollaboratorPermission, grant: bool}
 */
function memberPermissionCell(Collaborator $membership, CollaboratorPermission $permission, bool $grant): array
{
    return ['target' => 'member', 'id' => $membership->id, 'permission' => $permission, 'grant' => $grant];
}

beforeEach(function (): void {
    Notification::fake();

    $this->mod = Mod::factory()->create();
    $this->owner = $this->mod->owner;

    $this->ricky = User::factory()->create();
    $this->rickyRow = Collaborator::factory()->for($this->mod, 'authorable')->for($this->ricky, 'user')
        ->withPermissions([CollaboratorPermission::ManageCollaborators, CollaboratorPermission::ManageVersions, CollaboratorPermission::PinComments])
        ->create();

    $this->lua = User::factory()->create();
    $this->luaRow = Collaborator::factory()->for($this->mod, 'authorable')->for($this->lua, 'user')
        ->withPermissions([CollaboratorPermission::ManageVersions])
        ->create();

    $this->mira = User::factory()->create();
    $this->miraRow = Collaborator::factory()->for($this->mod, 'authorable')->for($this->mira, 'user')->create();
});

it('applies only changed cells', function (): void {
    $action = resolve(UpdateCollaboratorPermissions::class);

    // Ricky's page loaded while Lua still held Manage versions; the owner revokes it before Ricky saves.
    $action->execute($this->mod, $this->owner, [memberPermissionCell($this->luaRow, CollaboratorPermission::ManageVersions, false)]);
    $action->execute($this->mod, $this->ricky, [memberPermissionCell($this->miraRow, CollaboratorPermission::PinComments, true)]);

    expect($this->luaRow->fresh()->holds(CollaboratorPermission::ManageVersions))->toBeFalse()
        ->and($this->miraRow->fresh()->holds(CollaboratorPermission::PinComments))->toBeTrue();

    Notification::assertSentToTimes($this->mira, CollaboratorMembershipChangedNotification::class, 1);
    Notification::assertSentToTimes($this->lua, CollaboratorMembershipChangedNotification::class, 1);
});

it('aborts the whole save when one cell is denied', function (): void {
    expect(fn () => resolve(UpdateCollaboratorPermissions::class)->execute($this->mod, $this->ricky, [
        memberPermissionCell($this->miraRow, CollaboratorPermission::PinComments, true),
        memberPermissionCell($this->miraRow, CollaboratorPermission::ViewStats, true),
    ]))->toThrow(AuthorizationException::class)
        ->and($this->miraRow->fresh()->permissions())->toBeEmpty()
        ->and(TrackingEvent::query()->where('event_name', TrackingEventType::COLLABORATOR_PERMISSIONS->value)->exists())->toBeFalse();

    Notification::assertNothingSent();
});

it('requires a staff reason and posts to owner and member', function (): void {
    $staff = User::factory()->moderator()->create();
    $changes = [memberPermissionCell($this->luaRow, CollaboratorPermission::PinComments, true)];
    $action = resolve(UpdateCollaboratorPermissions::class);

    expect(fn () => $action->execute($this->mod, $staff, $changes))->toThrow(CollaboratorActionException::class)
        ->and($this->luaRow->fresh()->holds(CollaboratorPermission::PinComments))->toBeFalse();

    $action->execute($this->mod, $staff, $changes, new StaffModeration('Settling a team dispute', 'We gave you Pin comments back.'));

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::COLLABORATOR_PERMISSIONS->value)->sole();
    $recipients = Message::query()->with(['conversation.user1', 'conversation.user2'])->get()
        ->map(fn (Message $message): ?int => $message->conversation->moderatorChatUser()?->id)
        ->all();

    expect($event->is_moderation_action)->toBeTrue()
        ->and($event->reason)->toBe('Settling a team dispute')
        ->and($event->event_data['user_id'])->toBe($this->lua->id)
        ->and($event->event_data['granted'])->toBe([CollaboratorPermission::PinComments->value])
        ->and($recipients)->toEqualCanonicalizing([$this->owner->id, $this->lua->id])
        ->and($this->luaRow->fresh()->holds(CollaboratorPermission::PinComments))->toBeTrue();

    Notification::assertSentTo(
        $this->lua,
        CollaboratorMembershipChangedNotification::class,
        fn (CollaboratorMembershipChangedNotification $notification): bool => $notification->reason === 'Settling a team dispute',
    );
});

it('logs no moderation when the owner is staff', function (): void {
    $admin = User::factory()->admin()->create();
    $mod = Mod::factory()->for($admin, 'owner')->create();
    $membership = Collaborator::factory()->for($mod, 'authorable')->create();

    resolve(UpdateCollaboratorPermissions::class)->execute($mod, $admin, [memberPermissionCell($membership, CollaboratorPermission::ViewStats, true)]);

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::COLLABORATOR_PERMISSIONS->value)->sole();

    expect($event->is_moderation_action)->toBeFalse()
        ->and($event->reason)->toBeNull()
        ->and(Message::query()->exists())->toBeFalse()
        ->and($membership->fresh()->holds(CollaboratorPermission::ViewStats))->toBeTrue();
});

it('makes the saver the sender of an edited invite', function (): void {
    $invitee = User::factory()->create();
    $invitation = CollaboratorInvitation::factory()->for($this->mod, 'authorable')->for($invitee, 'user')
        ->withPermissions([CollaboratorPermission::PinComments])
        ->create(['invited_by_id' => $this->owner->id]);

    resolve(UpdateCollaboratorPermissions::class)->execute($this->mod, $this->ricky, [
        ['target' => 'invitation', 'id' => $invitation->id, 'permission' => CollaboratorPermission::ManageVersions, 'grant' => true],
    ]);

    $invitation->refresh();

    expect($invitation->invited_by_id)->toBe($this->ricky->id)
        ->and($invitation->permissions->all())->toEqualCanonicalizing([CollaboratorPermission::PinComments, CollaboratorPermission::ManageVersions])
        ->and($this->mod->isCollaborator($invitee))->toBeFalse();

    Notification::assertNotSentTo($invitee, CollaboratorMembershipChangedNotification::class);
});

it('treats a staff manager unticking manage collaborators as moderation', function (): void {
    $staff = User::factory()->moderator()->create();
    Collaborator::factory()->for($this->mod, 'authorable')->for($staff, 'user')
        ->withPermissions([CollaboratorPermission::ManageCollaborators])
        ->create();
    $changes = [memberPermissionCell($this->rickyRow, CollaboratorPermission::ManageCollaborators, false)];
    $action = resolve(UpdateCollaboratorPermissions::class);

    expect(fn () => $action->execute($this->mod, $staff, $changes))->toThrow(CollaboratorActionException::class)
        ->and($this->rickyRow->fresh()->isManager())->toBeTrue();

    $action->execute($this->mod, $staff, $changes, new StaffModeration('Manager dispute', 'Your Manage collaborators box was removed.'));

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::COLLABORATOR_PERMISSIONS->value)->sole();

    expect($event->is_moderation_action)->toBeTrue()
        ->and($event->reason)->toBe('Manager dispute')
        ->and($event->event_data['before'])->toBe(['manage_versions', 'pin_comments', 'manage_collaborators'])
        ->and($event->event_data['after'])->toBe(['manage_versions', 'pin_comments'])
        ->and($event->event_data['revoked'])->toBe(['manage_collaborators'])
        ->and($event->event_data['granted'])->toBe([])
        ->and($this->rickyRow->fresh()->isManager())->toBeFalse();
});

it('lets any manager tick manage collaborators but only the owner untick it on another manager', function (): void {
    $other = User::factory()->create();
    $otherRow = Collaborator::factory()->for($this->mod, 'authorable')->for($other, 'user')
        ->withPermissions([CollaboratorPermission::ManageCollaborators])
        ->create();
    $untick = [memberPermissionCell($otherRow, CollaboratorPermission::ManageCollaborators, false)];
    $action = resolve(UpdateCollaboratorPermissions::class);

    $action->execute($this->mod, $this->ricky, [memberPermissionCell($this->miraRow, CollaboratorPermission::ManageCollaborators, true)]);

    expect($this->miraRow->fresh()->isManager())->toBeTrue()
        ->and(fn () => $action->execute($this->mod, $this->ricky, $untick))->toThrow(AuthorizationException::class)
        ->and($otherRow->fresh()->isManager())->toBeTrue();

    $action->execute($this->mod, $this->owner, $untick);

    expect($otherRow->fresh()->isManager())->toBeFalse();
});

it('refuses a manager unticking a box they do not hold', function (): void {
    $banner = Collaborator::factory()->for($this->mod, 'authorable')
        ->withPermissions([CollaboratorPermission::BanFromIssues])
        ->create();

    expect(fn () => resolve(UpdateCollaboratorPermissions::class)->execute($this->mod, $this->ricky, [
        memberPermissionCell($banner, CollaboratorPermission::BanFromIssues, false),
    ]))->toThrow(AuthorizationException::class)
        ->and($banner->fresh()->holds(CollaboratorPermission::BanFromIssues))->toBeTrue()
        ->and(TrackingEvent::query()->where('event_name', TrackingEventType::COLLABORATOR_PERMISSIONS->value)->exists())->toBeFalse();

    Notification::assertNothingSent();
});

it('locks a manager out of their own column', function (): void {
    expect(fn () => resolve(UpdateCollaboratorPermissions::class)->execute($this->mod, $this->ricky, [
        memberPermissionCell($this->rickyRow, CollaboratorPermission::PinComments, false),
    ]))->toThrow(AuthorizationException::class)
        ->and($this->rickyRow->fresh()->holds(CollaboratorPermission::PinComments))->toBeTrue();
});

it('lets only staff edit the team of an ownerless mod', function (): void {
    $mod = Mod::factory()->create(['owner_id' => null]);
    $manager = User::factory()->create();
    Collaborator::factory()->for($mod, 'authorable')->for($manager, 'user')
        ->withPermissions([CollaboratorPermission::ManageCollaborators, CollaboratorPermission::PinComments])
        ->create();
    $membership = Collaborator::factory()->for($mod, 'authorable')->create();
    $changes = [memberPermissionCell($membership, CollaboratorPermission::PinComments, true)];
    $action = resolve(UpdateCollaboratorPermissions::class);

    expect(fn () => $action->execute($mod, $manager, $changes))->toThrow(AuthorizationException::class)
        ->and($membership->fresh()->holds(CollaboratorPermission::PinComments))->toBeFalse();

    $action->execute($mod, User::factory()->moderator()->create(), $changes, new StaffModeration('Claimable mod upkeep', 'You can pin comments again.'));

    expect($membership->fresh()->holds(CollaboratorPermission::PinComments))->toBeTrue();
});

it('refuses a cell for a member who has left', function (): void {
    $change = memberPermissionCell($this->miraRow, CollaboratorPermission::PinComments, true);
    $this->miraRow->delete();

    expect(fn () => resolve(UpdateCollaboratorPermissions::class)->execute($this->mod, $this->ricky, [$change]))
        ->toThrow(CollaboratorActionException::class);
});
