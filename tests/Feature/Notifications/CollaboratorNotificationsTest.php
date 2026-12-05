<?php

declare(strict_types=1);

use App\Enums\CollaboratorMembershipChange;
use App\Enums\CollaboratorPermission;
use App\Enums\NotificationColorRole;
use App\Models\CollaboratorInvitation;
use App\Models\Mod;
use App\Models\User;
use App\Notifications\CollaboratorInvitationAnsweredNotification;
use App\Notifications\CollaboratorInvitationNotification;
use App\Notifications\CollaboratorMembershipChangedNotification;
use App\Traits\ThrottlesOutboundEmail;
use Illuminate\Notifications\DatabaseNotification;

function storedNotification(User $user, object $notification): DatabaseNotification
{
    /** @var DatabaseNotification */
    return $user->notifications()->create([
        'id' => fake()->uuid(),
        'type' => $notification::class,
        'data' => $notification->toArray($user),
        'read_at' => null,
    ]);
}

function makeInvitation(): CollaboratorInvitation
{
    $mod = Mod::factory()->create(['name' => 'Example Mod']);

    return CollaboratorInvitation::factory()
        ->for(User::factory()->create(['name' => 'Invitee']), 'user')
        ->for(User::factory()->create(['name' => 'Inviter']), 'invitedBy')
        ->state(['authorable_type' => Mod::class, 'authorable_id' => $mod->id])
        ->withPermissions([CollaboratorPermission::EditDetails, CollaboratorPermission::PinComments])
        ->create();
}

it('throttles the mailing notifications', function (): void {
    expect(class_uses_recursive(CollaboratorInvitationNotification::class))->toContain(ThrottlesOutboundEmail::class)
        ->and(class_uses_recursive(CollaboratorMembershipChangedNotification::class))->toContain(ThrottlesOutboundEmail::class);
});

describe('CollaboratorInvitationNotification', function (): void {
    it('sends on both channels for a user and mail only on demand', function (): void {
        $notification = new CollaboratorInvitationNotification(makeInvitation());

        expect($notification->via(User::factory()->create()))->toBe(['database', 'mail'])
            ->and($notification->via(new stdClass))->toBe(['mail']);
    });

    it('stores plain values that survive the invitation being deleted', function (): void {
        $invitation = makeInvitation();
        $data = (new CollaboratorInvitationNotification($invitation))->toArray($invitation->user);

        expect($data)->toMatchArray([
            'invitation_id' => $invitation->id,
            'subject_name' => 'Example Mod',
            'inviter_name' => 'Inviter',
            'permissions' => ['Edit details', 'Pin comments'],
        ])->and($data['subject_url'])->toBeString();
    });

    it('presents the invite url from the stored record', function (): void {
        $invitation = makeInvitation();
        $record = storedNotification($invitation->user, new CollaboratorInvitationNotification($invitation));
        $invitation->delete();

        $presentation = CollaboratorInvitationNotification::presentDatabaseNotification($record);

        expect($presentation->url)->toContain('/collaborator-invitations/'.$invitation->id)
            ->and($presentation->iconColorRole)->toBe(NotificationColorRole::Blue)
            ->and($presentation->summary)->toContain('Inviter')->toContain('Example Mod');
    });

    it('names the subject and links the invitation in the mail', function (): void {
        $invitation = makeInvitation();
        $mail = (new CollaboratorInvitationNotification($invitation))->toMail($invitation->user);

        expect($mail->subject)->toContain('Example Mod')
            ->and($mail->actionUrl)->toContain('/collaborator-invitations/'.$invitation->id)
            ->and(implode(' ', $mail->introLines))->toContain('Edit details');
    });
});

describe('CollaboratorInvitationAnsweredNotification', function (): void {
    it('uses the database channel only', function (): void {
        $notification = new CollaboratorInvitationAnsweredNotification('Example Mod', 'https://example.test/mod/1', 'Invitee', true);

        expect($notification->via(User::factory()->create()))->toBe(['database']);
    });

    it('presents acceptance and decline differently', function (): void {
        $user = User::factory()->create();

        $accepted = CollaboratorInvitationAnsweredNotification::presentDatabaseNotification(
            storedNotification($user, new CollaboratorInvitationAnsweredNotification('Example Mod', 'https://example.test/mod/1', 'Invitee', true)),
        );
        $declined = CollaboratorInvitationAnsweredNotification::presentDatabaseNotification(
            storedNotification($user, new CollaboratorInvitationAnsweredNotification('Example Mod', 'https://example.test/mod/1', 'Invitee', false)),
        );

        expect($accepted->summary)->toContain('accepted')
            ->and($declined->summary)->toContain('declined')
            ->and($accepted->url)->toBe('https://example.test/mod/1');
    });
});

describe('CollaboratorMembershipChangedNotification', function (): void {
    it('mails removals and keeps permission changes in app', function (): void {
        $user = User::factory()->create();
        $removed = new CollaboratorMembershipChangedNotification(CollaboratorMembershipChange::Removed, 'Example Mod', 'https://example.test/mod/1', reason: 'Inactive');
        $changed = new CollaboratorMembershipChangedNotification(CollaboratorMembershipChange::PermissionsChanged, 'Example Mod', 'https://example.test/mod/1', ['Pin comments'], ['Edit details']);

        expect($removed->via($user))->toBe(['database', 'mail'])
            ->and($changed->via($user))->toBe(['database']);
    });

    it('includes the subject and reason in the removal mail', function (): void {
        $notification = new CollaboratorMembershipChangedNotification(CollaboratorMembershipChange::Removed, 'Example Mod', 'https://example.test/mod/1', reason: 'Inactive');

        $mail = $notification->toMail(User::factory()->create());

        expect($mail->subject)->toContain('Example Mod')
            ->and(implode(' ', $mail->introLines))->toContain('https://example.test/mod/1')->toContain('Inactive');
    });

    it('lists granted and revoked labels for a permission change', function (): void {
        $user = User::factory()->create();
        $notification = new CollaboratorMembershipChangedNotification(CollaboratorMembershipChange::PermissionsChanged, 'Example Mod', 'https://example.test/mod/1', ['Pin comments'], ['Edit details']);

        $presentation = CollaboratorMembershipChangedNotification::presentDatabaseNotification(storedNotification($user, $notification));

        expect($presentation->preview)->toContain('Granted: Pin comments')->toContain('Revoked: Edit details')
            ->and($presentation->url)->toBe('https://example.test/mod/1');
    });
});
