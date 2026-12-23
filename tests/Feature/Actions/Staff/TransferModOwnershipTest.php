<?php

declare(strict_types=1);

use App\Actions\Staff\DetachUserEmail;
use App\Actions\Staff\TransferModOwnership;
use App\Enums\CollaboratorPermission;
use App\Enums\TrackingEventType;
use App\Exceptions\StaffActionException;
use App\Models\CollaboratorGrant;
use App\Models\CollaboratorInvitation;
use App\Models\CommentBan;
use App\Models\Message;
use App\Models\Mod;
use App\Models\PublishingBlock;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Notifications\ModOwnershipChangedNotification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;

it('transfers ownership and records a moderation action', function (): void {
    Notification::fake();

    $staff = User::factory()->admin()->create();
    $previous = User::factory()->create();
    $next = User::factory()->create();
    $mod = Mod::factory()->recycle($previous)->create();

    resolve(TransferModOwnership::class)->execute($staff, $mod, $next, false, 'Original author asked us to', 'Message');

    expect($mod->fresh()->owner_id)->toBe($next->id);

    $event = TrackingEvent::query()
        ->where('event_name', TrackingEventType::MOD_OWNERSHIP_TRANSFER->value)
        ->sole();

    expect($event->is_moderation_action)->toBeTrue()
        ->and($event->reason)->toBe('Original author asked us to');
});

it('messages the previous owner and notifies the new owner', function (): void {
    Notification::fake();

    $staff = User::factory()->admin()->create();
    $previous = User::factory()->create();
    $next = User::factory()->create();
    $mod = Mod::factory()->recycle($previous)->create();

    resolve(TransferModOwnership::class)->execute($staff, $mod, $next, false, 'Handover', 'Message');

    Notification::assertNotSentTo($previous, ModOwnershipChangedNotification::class);
    Notification::assertSentTo($next, ModOwnershipChangedNotification::class);

    $message = Message::query()->sole();

    expect($message->conversation->moderatorChatUser()->id)->toBe($previous->id)
        ->and($message->content)->toBe("**Mod ownership transferred:** {$mod->name}\n\nMessage");
});

it('keeps the previous owner as a member without manage collaborators', function (): void {
    Notification::fake();

    $staff = User::factory()->admin()->create();
    $previous = User::factory()->create();
    $next = User::factory()->create();
    $mod = Mod::factory()->recycle($previous)->create();

    resolve(TransferModOwnership::class)->execute($staff, $mod, $next, true, 'Handover', 'Message');

    $permissions = $mod->fresh()->membershipFor($previous)?->permissions();

    expect($permissions)->toHaveCount(12)
        ->and($permissions)->not->toContain(CollaboratorPermission::ManageCollaborators);
});

it('does not keep the previous owner as a member when not asked', function (): void {
    Notification::fake();

    $staff = User::factory()->admin()->create();
    $previous = User::factory()->create();
    $next = User::factory()->create();
    $mod = Mod::factory()->recycle($previous)->create();

    resolve(TransferModOwnership::class)->execute($staff, $mod, $next, false, 'Handover', 'Message');

    expect($mod->fresh()->collaborators->pluck('id')->all())->not->toContain($previous->id);
});

it("drops the new owner's membership and pending invite on transfer", function (): void {
    Notification::fake();

    $staff = User::factory()->admin()->create();
    $previous = User::factory()->create();
    $next = User::factory()->create();
    $mod = Mod::factory()->recycle($previous)->create();
    $mod->addCollaborator($next);
    CollaboratorInvitation::factory()->for($mod, 'authorable')->for($next, 'user')->create();

    resolve(TransferModOwnership::class)->execute($staff, $mod, $next, false, 'Handover', 'Message');

    expect($mod->memberships()->where('user_id', $next->id)->exists())->toBeFalse()
        ->and($mod->collaboratorInvitations()->where('user_id', $next->id)->exists())->toBeFalse()
        ->and(CollaboratorGrant::query()->count())->toBe(0);
});

it("lifts the new owner's comment ban on the mod", function (): void {
    Notification::fake();

    $staff = User::factory()->admin()->create();
    $next = User::factory()->create();
    $mod = Mod::factory()->create();
    CommentBan::factory()->for($mod, 'bannable')->for($next, 'user')->create();

    resolve(TransferModOwnership::class)->execute($staff, $mod, $next, false, 'Handover', 'Message');

    expect($mod->commentBans()->where('user_id', $next->id)->exists())->toBeFalse();
});

it('refuses to transfer to the current owner', function (): void {
    $staff = User::factory()->admin()->create();
    $owner = User::factory()->create();
    $mod = Mod::factory()->recycle($owner)->create();

    resolve(TransferModOwnership::class)->execute($staff, $mod, $owner, false, 'nope', 'Message');
})->throws(StaffActionException::class, 'That user already owns this mod.');

it('refuses to transfer to a banned account', function (): void {
    $staff = User::factory()->admin()->create();
    $owner = User::factory()->create();
    $banned = User::factory()->create();
    $banned->ban();

    $mod = Mod::factory()->recycle($owner)->create();

    resolve(TransferModOwnership::class)->execute($staff, $mod, $banned->fresh(), false, 'nope', 'Message');
})->throws(StaffActionException::class, 'Cannot transfer ownership to a banned account.');

it('refuses to transfer to a member blocked from mods', function (): void {
    $staff = User::factory()->admin()->create();
    $owner = User::factory()->create();
    $next = User::factory()->create();
    PublishingBlock::factory()->for($next, 'user')->create();
    $mod = Mod::factory()->recycle($owner)->create();

    resolve(TransferModOwnership::class)->execute($staff, $mod, $next, false, 'nope', 'Message');
})->throws(StaffActionException::class, 'Cannot transfer ownership to an account that is blocked from mods.');

it("transfers a blocked owner's mod and lets the new owner publish it", function (): void {
    Notification::fake();

    $staff = User::factory()->admin()->create();
    $owner = User::factory()->create();
    $next = User::factory()->create();
    PublishingBlock::factory()->for($owner, 'user')->create();
    $mod = Mod::factory()->recycle($owner)->unpublished()->create(['pre_block_published_at' => now()->subMonth()]);

    resolve(TransferModOwnership::class)->execute($staff, $mod, $next, false, 'Handover', 'Message');

    $transferred = $mod->fresh();

    expect($transferred->owner_id)->toBe($next->id)
        ->and($transferred->pre_block_published_at)->toBeNull();

    $transferred->published_at = now();
    $transferred->save();

    expect($mod->fresh()->published_at)->not->toBeNull();
});

it('still transfers to a member blocked only from addons', function (): void {
    Notification::fake();

    $staff = User::factory()->admin()->create();
    $next = User::factory()->create();
    PublishingBlock::factory()->addons()->for($next, 'user')->create();
    $mod = Mod::factory()->create();

    resolve(TransferModOwnership::class)->execute($staff, $mod, $next, false, 'Handover', 'Message');

    expect($mod->fresh()->owner_id)->toBe($next->id);
});

it('refuses to transfer to a locked account', function (): void {
    $staff = User::factory()->admin()->create();
    $owner = User::factory()->create();
    $locked = User::factory()->create();
    $mod = Mod::factory()->recycle($owner)->create();

    // Exactly what LockAccount leaves behind: an undeliverable address that can never verify.
    resolve(DetachUserEmail::class)->execute($locked, false);

    resolve(TransferModOwnership::class)->execute($staff, $mod, $locked->fresh(), false, 'nope', 'Message');
})->throws(StaffActionException::class, 'Cannot transfer ownership to an account with an unverified email address.');

it('refuses to transfer to an account that has never verified its email', function (): void {
    $staff = User::factory()->admin()->create();
    $owner = User::factory()->create();
    $unverified = User::factory()->unverified()->create();
    $mod = Mod::factory()->recycle($owner)->create();

    resolve(TransferModOwnership::class)->execute($staff, $mod, $unverified, false, 'nope', 'Message');
})->throws(StaffActionException::class, 'Cannot transfer ownership to an account with an unverified email address.');

it('refuses to transfer to someone with a block relationship with an author', function (): void {
    $staff = User::factory()->admin()->create();
    $owner = User::factory()->create();
    $author = User::factory()->create();
    $next = User::factory()->create();

    $mod = Mod::factory()->recycle($owner)->create();
    $mod->addCollaborator($author);

    $next->block($author);

    resolve(TransferModOwnership::class)->execute($staff, $mod, $next, false, 'nope', 'Message');
})->throws(StaffActionException::class);

it('refuses a moderator', function (): void {
    $moderator = User::factory()->moderator()->create();
    $owner = User::factory()->create();
    $next = User::factory()->create();
    $mod = Mod::factory()->recycle($owner)->create();

    resolve(TransferModOwnership::class)->execute($moderator, $mod, $next, false, 'nope', 'Message');
})->throws(AuthorizationException::class);

it('refuses a regular user', function (): void {
    $actor = User::factory()->create();
    $owner = User::factory()->create();
    $next = User::factory()->create();
    $mod = Mod::factory()->recycle($owner)->create();

    resolve(TransferModOwnership::class)->execute($actor, $mod, $next, false, 'nope', 'Message');
})->throws(AuthorizationException::class);
