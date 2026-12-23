<?php

declare(strict_types=1);

use App\Enums\TrackingEventType;
use App\Models\User;

dataset('staff action event types', [
    TrackingEventType::USER_EMAIL_CHANGE,
    TrackingEventType::USER_EMAIL_REMOVE,
    TrackingEventType::USER_PASSWORD_RESET_SENT,
    TrackingEventType::USER_PASSWORD_INVALIDATE,
    TrackingEventType::USER_MFA_REMOVE,
    TrackingEventType::USER_DISCORD_UNLINK,
    TrackingEventType::USER_ACCOUNT_LOCK,
    TrackingEventType::USER_PHOTO_REMOVE,
    TrackingEventType::USER_WARN,
    TrackingEventType::USER_MOD_BLOCK,
    TrackingEventType::USER_MOD_UNBLOCK,
    TrackingEventType::USER_ADDON_BLOCK,
    TrackingEventType::USER_ADDON_UNBLOCK,
    TrackingEventType::USER_BAN_CHANGE,
]);

it('keeps ban changes in the permanent ban trail and announces them to staff', function (): void {
    expect(TrackingEventType::banAuditTrail())->toContain(TrackingEventType::USER_BAN_CHANGE)
        ->and(TrackingEventType::USER_BAN_CHANGE->postsToStaffDiscord())->toBeTrue();
});

it('titles the warning chat entry and leaves it out of the permanent ban trail', function (): void {
    expect(TrackingEventType::USER_WARN->moderatorChatTitle())->toBe('Warning')
        ->and(TrackingEventType::banAuditTrail())->not->toContain(TrackingEventType::USER_WARN);
});

it('titles the publishing block chat entries and leaves them out of the permanent ban trail', function (TrackingEventType $type, string $title): void {
    expect($type->moderatorChatTitle())->toBe($title)
        ->and(TrackingEventType::banAuditTrail())->not->toContain($type);
})->with([
    [TrackingEventType::USER_MOD_BLOCK, 'Blocked from mods'],
    [TrackingEventType::USER_MOD_UNBLOCK, 'Unblocked from mods'],
    [TrackingEventType::USER_ADDON_BLOCK, 'Blocked from addons'],
    [TrackingEventType::USER_ADDON_UNBLOCK, 'Unblocked from addons'],
]);

it('flags every staff action as a moderation action', function (TrackingEventType $type): void {
    expect($type->isModerationAction())->toBeTrue()
        ->and(TrackingEventType::moderationActions())->toContain($type);
})->with('staff action event types');

it('maps every staff action to the User model', function (TrackingEventType $type): void {
    expect($type->getTrackableModel())->toBe(User::class)
        ->and($type->requiresTrackable())->toBeTrue();
})->with('staff action event types');

it('renders presentation data for every staff action', function (TrackingEventType $type): void {
    expect($type->getName())->not->toBeEmpty()
        ->and($type->getDescription())->not->toBeEmpty()
        ->and($type->getIcon())->not->toBeEmpty()
        ->and($type->getColor())->not->toBeEmpty();
})->with('staff action event types');
