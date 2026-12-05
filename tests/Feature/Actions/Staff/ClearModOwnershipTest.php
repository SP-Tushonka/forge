<?php

declare(strict_types=1);

use App\Actions\Staff\ClearModOwnership;
use App\Enums\CollaboratorPermission;
use App\Enums\TrackingEventType;
use App\Exceptions\StaffActionException;
use App\Models\Message;
use App\Models\Mod;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Notifications\ModOwnershipChangedNotification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;

it('clears the owner and records a moderation action', function (): void {
    Notification::fake();

    $staff = User::factory()->admin()->create();
    $owner = User::factory()->create();
    $mod = Mod::factory()->recycle($owner)->create();

    resolve(ClearModOwnership::class)->execute($staff, $mod, false, 'Account was compromised', 'Message');

    expect($mod->fresh()->owner_id)->toBeNull();

    $event = TrackingEvent::query()
        ->where('event_name', TrackingEventType::MOD_OWNERSHIP_CLEARED->value)
        ->sole();

    expect($event->is_moderation_action)->toBeTrue()
        ->and($event->reason)->toBe('Account was compromised');
});

it('messages the previous owner in their Moderator chat instead of notifying them', function (): void {
    Notification::fake();

    $staff = User::factory()->admin()->create();
    $owner = User::factory()->create();
    $mod = Mod::factory()->recycle($owner)->create();

    resolve(ClearModOwnership::class)->execute($staff, $mod, false, 'Cleared', 'Message');

    Notification::assertNotSentTo($owner, ModOwnershipChangedNotification::class);

    $message = Message::query()->sole();

    expect($message->conversation->moderatorChatUser()->id)->toBe($owner->id)
        ->and($message->content)->toBe("**Mod ownership removed:** {$mod->name}\n\nMessage");
});

it('keeps the previous owner as a member without manage collaborators', function (): void {
    Notification::fake();

    $staff = User::factory()->admin()->create();
    $owner = User::factory()->create();
    $mod = Mod::factory()->recycle($owner)->create();

    resolve(ClearModOwnership::class)->execute($staff, $mod, true, 'Cleared', 'Message');

    $permissions = $mod->fresh()->membershipFor($owner)?->permissions();

    expect($permissions)->toHaveCount(12)
        ->and($permissions)->not->toContain(CollaboratorPermission::ManageCollaborators);
});

it('does not keep the previous owner as a member when not asked', function (): void {
    Notification::fake();

    $staff = User::factory()->admin()->create();
    $owner = User::factory()->create();
    $mod = Mod::factory()->recycle($owner)->create();

    resolve(ClearModOwnership::class)->execute($staff, $mod, false, 'Cleared', 'Message');

    expect($mod->fresh()->isCollaborator($owner))->toBeFalse();
});

it('refuses when the mod is already unowned', function (): void {
    $staff = User::factory()->admin()->create();
    $mod = Mod::factory()->create(['owner_id' => null]);

    resolve(ClearModOwnership::class)->execute($staff, $mod, false, 'nope', 'Message');
})->throws(StaffActionException::class, 'This mod has no owner to clear.');

it('refuses a moderator', function (): void {
    $moderator = User::factory()->moderator()->create();
    $owner = User::factory()->create();
    $mod = Mod::factory()->recycle($owner)->create();

    resolve(ClearModOwnership::class)->execute($moderator, $mod, false, 'nope', 'Message');
})->throws(AuthorizationException::class);

it('refuses a regular user', function (): void {
    $actor = User::factory()->create();
    $owner = User::factory()->create();
    $mod = Mod::factory()->recycle($owner)->create();

    resolve(ClearModOwnership::class)->execute($actor, $mod, false, 'nope', 'Message');
})->throws(AuthorizationException::class);
