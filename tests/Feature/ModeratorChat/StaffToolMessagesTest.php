<?php

declare(strict_types=1);

use App\Enums\StaffActionType;
use App\Models\Message;
use App\Models\Mod;
use App\Models\OAuthConnection;
use App\Models\User;
use App\Notifications\ModOwnershipChangedNotification;
use App\Notifications\StaffAccountActionNotification;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * The content of every Moderator chat entry the user received.
 *
 * @return list<string>
 */
function staffToolEntriesFor(User $user): array
{
    return Message::query()->get()
        ->filter(fn (Message $message): bool => $message->conversation->moderatorChatUser()?->id === $user->id)
        ->pluck('content')
        ->values()
        ->all();
}

dataset('account actions', [
    'changeEmail' => ['changeEmail', 'Email address changed', fn (): User => User::factory()->create()],
    'removeEmail' => ['removeEmail', 'Email address removed', fn (): User => User::factory()->create()],
    'sendPasswordReset' => ['sendPasswordReset', 'Password reset email sent', fn (): User => User::factory()->create()],
    'invalidatePassword' => ['invalidatePassword', 'Password reset required', fn (): User => User::factory()->create()],
    'removeTwoFactor' => ['removeTwoFactor', 'Two-factor authentication removed', fn (): User => User::factory()->withMfa()->create()],
    'unlinkDiscord' => ['unlinkDiscord', 'Discord account unlinked', function (): User {
        $user = User::factory()->create();
        OAuthConnection::factory()->for($user)->create(['provider' => 'discord']);

        return $user->fresh();
    }],
    'removeAvatar' => ['removeAvatar', 'Profile image removed', fn (): User => User::factory()->create(['profile_photo_path' => 'avatars/x.png'])],
    'removeCover' => ['removeCover', 'Profile image removed', fn (): User => User::factory()->create(['cover_photo_path' => 'covers/x.png'])],
    'editProfile' => ['editProfile', 'Profile edited', fn (): User => User::factory()->create()],
]);

it("each account action requires a user message and posts it to the user's chat", function (string $action, string $title, Closure $makeTarget): void {
    Notification::fake();

    $staff = User::factory()->admin()->create();
    $target = $makeTarget();

    $run = fn (string $message): Testable => Livewire::actingAs($staff)
        ->test('admin.staff-tools.user-tool', ['userId' => $target->id])
        ->call('confirm', $action)
        ->set('newEmail', 'changed@example.com')
        ->set('profileAbout', 'Changed by staff')
        ->set('reason', 'Internal note')
        ->set('userMessage', $message)
        ->call('runAction');

    $run('')->assertHasErrors(['userMessage' => 'required']);
    $run('   ')->assertHasErrors(['userMessage' => 'required']);
    $run(str_repeat('a', 1001))->assertHasErrors(['userMessage' => 'max']);

    expect(staffToolEntriesFor($target))->toBeEmpty();

    $run('Please read this.')->assertHasNoErrors();

    expect(staffToolEntriesFor($target))->toBe(["**{$title}**\n\nPlease read this."]);
})->with('account actions');

it('lockAccount needs no user message and posts nothing', function (): void {
    Notification::fake();

    $staff = User::factory()->admin()->create();
    $target = User::factory()->create();

    Livewire::actingAs($staff)
        ->test('admin.staff-tools.user-tool', ['userId' => $target->id])
        ->call('confirm', 'lockAccount')
        ->set('reason', 'Account hijacked')
        ->call('runAction')
        ->assertHasNoErrors();

    expect(Message::query()->count())->toBe(0);
});

it('security emails carry the user message and no bell entry', function (): void {
    Notification::fake();

    $staff = User::factory()->admin()->create();
    $target = User::factory()->withMfa()->create();

    Livewire::actingAs($staff)
        ->test('admin.staff-tools.user-tool', ['userId' => $target->id])
        ->call('confirm', 'removeTwoFactor')
        ->set('reason', 'Internal note')
        ->set('userMessage', 'We removed it for you.')
        ->call('runAction')
        ->assertHasNoErrors();

    Notification::assertSentTo($target, StaffAccountActionNotification::class, function (StaffAccountActionNotification $notification) use ($target): bool {
        $rendered = (string) $notification->toMail($target)->render();

        return $notification->via($target) === ['mail']
            && str_contains($rendered, 'Message from the moderators:')
            && str_contains($rendered, 'We removed it for you.')
            && ! str_contains($rendered, 'Internal note');
    });
});

it('keeps the bell entry and the reason for notifications that are not sent through chat', function (): void {
    $user = User::factory()->create();
    $notification = new StaffAccountActionNotification(StaffActionType::AccountLocked, 'Account hijacked');

    expect($notification->via($user))->toBe(['database', 'mail'])
        ->and((string) $notification->toMail($user)->render())->toContain('Reason given by staff:');
});

it('photo removal sends no notification', function (): void {
    Notification::fake();

    $staff = User::factory()->admin()->create();
    $target = User::factory()->create(['profile_photo_path' => 'avatars/x.png']);

    Livewire::actingAs($staff)
        ->test('admin.staff-tools.user-tool', ['userId' => $target->id])
        ->call('confirm', 'removeAvatar')
        ->set('reason', 'Internal note')
        ->set('userMessage', 'Your avatar was removed.')
        ->call('runAction')
        ->assertHasNoErrors();

    Notification::assertNotSentTo($target, StaffAccountActionNotification::class);
});

it('ownership transfer messages only the previous owner, and the new owner keeps the notification', function (): void {
    Notification::fake();

    $staff = User::factory()->admin()->create();
    $previous = User::factory()->create();
    $next = User::factory()->create();
    $mod = Mod::factory()->recycle($previous)->create(['name' => 'Foo']);

    $run = fn (string $message): Testable => Livewire::actingAs($staff)
        ->test('admin.staff-tools.mod-tool', ['modId' => $mod->id])
        ->call('selectNewOwner', $next->id)
        ->set('ownershipReason', 'Internal note')
        ->set('ownershipUserMessage', $message)
        ->call('transferOwnership');

    $run('')->assertHasErrors(['ownershipUserMessage' => 'required']);
    $run('   ')->assertHasErrors(['ownershipUserMessage' => 'required']);
    $run(str_repeat('a', 1001))->assertHasErrors(['ownershipUserMessage' => 'max']);

    expect($mod->fresh()->owner_id)->toBe($previous->id);

    $run('Handing it over.')->assertHasNoErrors();

    expect($mod->fresh()->owner_id)->toBe($next->id)
        ->and(staffToolEntriesFor($previous))->toBe(["**Mod ownership transferred:** Foo\n\nHanding it over."])
        ->and(staffToolEntriesFor($next))->toBeEmpty();

    Notification::assertSentTo($next, ModOwnershipChangedNotification::class);
    Notification::assertNotSentTo($previous, ModOwnershipChangedNotification::class);
});

it('ownership clear messages the previous owner and requires the user message', function (): void {
    Notification::fake();

    $staff = User::factory()->admin()->create();
    $owner = User::factory()->create();
    $mod = Mod::factory()->recycle($owner)->create(['name' => 'Foo']);

    Livewire::actingAs($staff)
        ->test('admin.staff-tools.mod-tool', ['modId' => $mod->id])
        ->set('ownershipReason', 'Internal note')
        ->call('clearOwnership')
        ->assertHasErrors(['ownershipUserMessage' => 'required'])
        ->set('ownershipUserMessage', 'You no longer own it.')
        ->call('clearOwnership')
        ->assertHasNoErrors();

    expect($mod->fresh()->owner_id)->toBeNull()
        ->and(staffToolEntriesFor($owner))->toBe(["**Mod ownership removed:** Foo\n\nYou no longer own it."]);

    Notification::assertNotSentTo($owner, ModOwnershipChangedNotification::class);
});

it('ownership on an unowned mod shows no message field and posts nothing', function (): void {
    Notification::fake();

    $staff = User::factory()->admin()->create();
    $next = User::factory()->create();
    $mod = Mod::factory()->create(['owner_id' => null]);

    Livewire::actingAs($staff)
        ->test('admin.staff-tools.mod-tool', ['modId' => $mod->id])
        ->assertDontSee('Sent to the user as a message from Moderator.')
        ->call('selectNewOwner', $next->id)
        ->set('ownershipReason', 'Internal note')
        ->call('transferOwnership')
        ->assertHasNoErrors();

    expect($mod->fresh()->owner_id)->toBe($next->id)
        ->and(Message::query()->count())->toBe(0);
});
