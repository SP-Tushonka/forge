<?php

declare(strict_types=1);

use App\Actions\Staff\ChangeBan;
use App\Enums\TrackingEventType;
use App\Exceptions\StaffActionException;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Notifications\UserBannedNotification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    Notification::fake();
    $this->withoutDefer();
    $this->travelTo(Date::parse('2026-12-23 15:00:00'));
    $this->staff = User::factory()->admin()->create();
    $this->target = User::factory()->create();
    $this->actingAs($this->staff);
    $this->change = fn (string $duration, string $banReason = 'New reason') => resolve(ChangeBan::class)
        ->execute($this->staff, $this->target, $duration, $banReason, 'Appeal accepted');
});

it('counts the new length from today', function (): void {
    $moderator = User::factory()->seniorModerator()->create();
    $this->travel(-3)->days();
    $original = $this->target->ban([
        'comment' => 'Spam',
        'expired_at' => now()->addDays(7),
        'created_by_type' => User::class,
        'created_by_id' => $moderator->id,
    ]);
    $this->travel(3)->days();

    ($this->change)('14_days');

    $ban = $this->target->bans()->sole();

    expect($ban->id)->toBe($original->id)
        ->and($ban->expired_at?->toIso8601String())->toBe(now()->addDays(14)->toIso8601String())
        ->and($ban->comment)->toBe('New reason')
        ->and($ban->created_at?->toIso8601String())->toBe(now()->subDays(3)->toIso8601String())
        ->and($ban->created_by_id)->toBe($moderator->id);
});

it('makes a ban permanent and a permanent ban temporary', function (): void {
    $this->target->ban(['expired_at' => now()->addDays(7)]);

    ($this->change)('permanent');
    expect($this->target->bans()->sole()->expired_at)->toBeNull();

    ($this->change)('30_days');
    expect($this->target->bans()->sole()->expired_at?->toIso8601String())->toBe(now()->addDays(30)->toIso8601String());
});

it('keeps the end when only the reason changes', function (): void {
    $this->target->ban(['comment' => 'Spma', 'expired_at' => now()->addDays(7)]);

    ($this->change)(ChangeBan::KEEP, 'Spam');

    $ban = $this->target->bans()->sole();

    expect($ban->comment)->toBe('Spam')
        ->and($ban->expired_at?->toIso8601String())->toBe(now()->addDays(7)->toIso8601String())
        ->and(TrackingEvent::query()->where('event_name', TrackingEventType::USER_BAN_CHANGE->value)->sole()->reason)->toBe('Appeal accepted');
});

it('leaves one ban when the member holds two', function (): void {
    $expired = $this->target->ban(['expired_at' => now()->subYear()]);
    $this->target->ban(['expired_at' => now()->addDays(5)]);
    $longest = $this->target->ban(['expired_at' => now()->addDays(30), 'metas' => ['active_warnings' => 3]]);

    ($this->change)('24_hours');

    expect($this->target->bans()->pluck('id')->all())->toBe([$expired->id, $longest->id])
        ->and($longest->fresh()->metas)->toEqual(['active_warnings' => 3, 'changed' => true]);

    $this->travel(25)->hours();

    expect($this->target->fresh()->isBanned())->toBeFalse();
});

it('records one entry with the old and new end', function (): void {
    $this->target->ban(['expired_at' => now()->addDays(7)]);

    ($this->change)('permanent');

    $event = TrackingEvent::query()->where('visitable_id', $this->target->id)->where('is_moderation_action', true)->sole();

    expect($event->event_name)->toBe(TrackingEventType::USER_BAN_CHANGE->value)
        ->and($event->visitor_id)->toBe($this->staff->id)
        ->and($event->reason)->toBe('Appeal accepted (was: ends December 30, 2026 at 3:00 PM UTC, now: permanent)');
});

it('tells the member once that the ban changed', function (): void {
    $this->target->ban(['expired_at' => now()->addDays(7)]);

    ($this->change)('14_days');

    Notification::assertSentToTimes($this->target, UserBannedNotification::class, 1);
    Notification::assertSentTo($this->target, UserBannedNotification::class, fn (UserBannedNotification $notification): bool => $notification->changed);
});

it('refuses when the ban has ended', function (bool $expired): void {
    if ($expired) {
        $this->target->ban(['expired_at' => now()->subMinute()]);
    }

    expect(fn () => ($this->change)('14_days'))->toThrow(StaffActionException::class, 'This ban has already ended.')
        ->and(TrackingEvent::query()->where('event_name', TrackingEventType::USER_BAN_CHANGE->value)->exists())->toBeFalse()
        ->and($this->target->fresh()->isBanned())->toBeFalse();

    Notification::assertNothingSent();
})->with(['never banned' => false, 'expired' => true]);

it('refuses someone who may not ban the member', function (): void {
    $this->target->ban(['expired_at' => now()->addDays(7)]);
    $this->staff = User::factory()->moderator()->create();

    expect(fn () => ($this->change)('1_hour'))->toThrow(AuthorizationException::class)
        ->and($this->target->bans()->sole()->expired_at?->toIso8601String())->toBe(now()->addDays(7)->toIso8601String());
});
