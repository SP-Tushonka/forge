<?php

declare(strict_types=1);

use App\Actions\Staff\IssueWarning;
use App\Enums\TrackingEventType;
use App\Models\Message;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Models\UserWarning;
use App\Notifications\UserBannedNotification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;

/**
 * The content of every Moderator chat entry the user received.
 *
 * @return list<string>
 */
function warningChatEntriesFor(User $user): array
{
    return Message::query()->get()
        ->filter(fn (Message $message): bool => $message->conversation->moderatorChatUser()?->id === $user->id)
        ->pluck('content')
        ->values()
        ->all();
}

beforeEach(function (): void {
    Notification::fake();
    $this->freezeSecond();
    $this->staff = User::factory()->moderator()->create();
    $this->target = User::factory()->create();
    $this->actingAs($this->staff);
});

it('records a warning, logs it and messages the member', function (): void {
    $warning = resolve(IssueWarning::class)->execute($this->staff, $this->target, 'Spam in comments', 'Please stop posting links.');

    expect($warning->reason)->toBe('Spam in comments')
        ->and($warning->issued_by_id)->toBe($this->staff->id)
        ->and($warning->ban_id)->toBeNull()
        ->and($this->target->fresh()->isBanned())->toBeFalse();

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::USER_WARN->value)->sole();
    expect($event->is_moderation_action)->toBeTrue()->and($event->reason)->toBe('Spam in comments')
        ->and(warningChatEntriesFor($this->target))->toBe(["**Warning**\n\nPlease stop posting links.\n\nYou now have 1 active warning. Warnings expire 2 years after they are issued."]);
    Notification::assertNotSentTo($this->target, UserBannedNotification::class);
});

it('bans automatically at each step', function (int $existing, string $duration, ?Closure $endsAt, string $span): void {
    UserWarning::factory()->count($existing)->for($this->target)->create();
    $warning = resolve(IssueWarning::class)->execute($this->staff, $this->target, 'Reason', 'Final straw.');

    $ban = $this->target->bans()->sole();
    $count = $existing + 1;
    expect($warning->ban_id)->toBe($ban->id)
        ->and($ban->comment)->toBe('Final straw.')
        ->and($ban->metas)->toBe(['active_warnings' => $count])
        ->and($ban->created_by_id)->toBe($this->staff->id)
        ->and($ban->expired_at?->toIso8601String())->toBe($endsAt instanceof Closure ? $endsAt()->toIso8601String() : null);
    Notification::assertSentTo($this->target, UserBannedNotification::class);
    expect(TrackingEvent::query()->where('event_name', TrackingEventType::USER_BAN->value)->sole()->reason)
        ->toBe(sprintf('Automatic ban: %d active warnings', $count))
        ->and(warningChatEntriesFor($this->target)[0])->toEndWith("You now have {$count} active warnings. Warnings expire 2 years after they are issued.\n\nBecause of this, your account has been banned {$span}.");
})->with([
    [1, '7_days', fn () => now()->addWeek(), 'for 7 days'],
    [2, '30_days', fn () => now()->addMonth(), 'for 30 days'],
    [3, 'permanent', null, 'permanently'],
    [5, 'permanent', null, 'permanently'],
]);

it('ignores expired warnings when counting', function (): void {
    UserWarning::factory()->count(3)->for($this->target)->expired()->create();

    resolve(IssueWarning::class)->execute($this->staff, $this->target, 'Reason', 'Careful.');

    expect($this->target->bans()->count())->toBe(0)
        ->and(warningChatEntriesFor($this->target)[0])->toContain('You now have 1 active warning.');
});

it('adds no ban when a longer ban is already in force', function (): void {
    UserWarning::factory()->for($this->target)->create();
    $this->target->ban(['expired_at' => now()->addDays(20)]);

    $warning = resolve(IssueWarning::class)->execute($this->staff, $this->target, 'Reason', 'Noted.');

    expect($this->target->bans()->count())->toBe(1)
        ->and($warning->ban_id)->toBeNull()
        ->and(warningChatEntriesFor($this->target)[0])->not->toContain('Because of this');
    Notification::assertNotSentTo($this->target, UserBannedNotification::class);
});

it('adds the step ban during a shorter temporary ban', function (): void {
    UserWarning::factory()->count(2)->for($this->target)->create();
    $this->target->ban(['expired_at' => now()->addDays(2)]);

    $warning = resolve(IssueWarning::class)->execute($this->staff, $this->target, 'Reason', 'Again.');

    $inForce = $this->target->banInForce();
    expect($this->target->bans()->count())->toBe(2)
        ->and($warning->ban_id)->not->toBeNull()
        ->and($inForce?->id)->toBe($warning->ban_id)
        ->and($inForce?->expired_at?->toIso8601String())->toBe(now()->addMonth()->toIso8601String());
});

it('refuses a warning the policy denies', function (): void {
    $senior = User::factory()->seniorModerator()->create();

    expect(fn () => resolve(IssueWarning::class)->execute($this->staff, $senior, 'Reason', 'Nope.'))
        ->toThrow(AuthorizationException::class)
        ->and(UserWarning::query()->count())->toBe(0)
        ->and(warningChatEntriesFor($senior))->toBeEmpty();
});

it('previews what the next warning will do', function (): void {
    UserWarning::factory()->count(2)->for($this->target)->create();

    $outcome = resolve(IssueWarning::class)->outcomeFor($this->target);

    expect($outcome->activeWarnings)->toBe(3)
        ->and($outcome->banDuration)->toBe('30_days')
        ->and($outcome->banEndsAt?->toIso8601String())->toBe(now()->addMonth()->toIso8601String())
        ->and($outcome->addsBan())->toBeTrue();
});
