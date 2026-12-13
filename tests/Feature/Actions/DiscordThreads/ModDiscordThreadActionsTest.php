<?php

declare(strict_types=1);

use App\Actions\DiscordThreads\RequestModDiscordThread;
use App\Actions\DiscordThreads\ReviewModDiscordThread;
use App\Actions\DiscordThreads\WithdrawModDiscordThread;
use App\Actions\Staff\ClearModOwnership;
use App\Actions\Staff\TransferModOwnership;
use App\Enums\ClaimVerificationMethod;
use App\Enums\ModDiscordThreadDecision as Decision;
use App\Enums\ModDiscordThreadStatus as Status;
use App\Enums\TrackingEventType;
use App\Models\DiscordThread;
use App\Models\Mod;
use App\Models\ModClaim;
use App\Models\ModDiscordThread;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Notifications\ModDiscordThreadDecisionNotification;
use App\Services\Claim\ModClaimService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->mod = Mod::factory()->create();
    $this->owner = $this->mod->owner;
    $this->moderator = User::factory()->moderator()->create();
});

it('creates a pending request and stores the snowflake exactly', function (): void {
    DiscordThread::factory()->create(['id' => 1449152187339276299]);

    $request = resolve(RequestModDiscordThread::class)->execute($this->owner, $this->mod, '1449152187339276299');

    expect($request->fresh()->status)->toBe(Status::Pending)
        ->and($request->fresh()->discord_thread_id)->toBe(1449152187339276299)
        ->and($request->requested_by_user_id)->toBe($this->owner->id);
});

it('rejects an invalid request', function (string $case): void {
    $thread = DiscordThread::factory()->create();
    $threadId = (string) $thread->id;

    match ($case) {
        'locked' => $thread->update(['locked' => true]),
        'missing' => $threadId = '1449152187339276299',
        'malformed' => $threadId = '1e18',
        'second pending' => ModDiscordThread::factory()->for($this->mod)->create(),
        'already approved' => ModDiscordThread::factory()->approved()->for($this->mod)->create(['discord_thread_id' => $thread->id]),
        'ownership moved' => Mod::query()->withoutGlobalScopes()->whereKey($this->mod->id)->update(['owner_id' => User::factory()->create()->id]),
    };

    expect(fn () => resolve(RequestModDiscordThread::class)->execute($this->owner, $this->mod, $threadId))
        ->toThrow(ValidationException::class);
})->with(['locked', 'missing', 'malformed', 'second pending', 'already approved', 'ownership moved']);

it('leaves the approved row approved when a new request is made', function (): void {
    $approved = ModDiscordThread::factory()->approved()->for($this->mod)->create();
    $thread = DiscordThread::factory()->create();

    resolve(RequestModDiscordThread::class)->execute($this->owner, $this->mod, (string) $thread->id);

    expect($approved->fresh()->status)->toBe(Status::Approved)
        ->and($this->mod->discordThreadRequests()->count())->toBe(2);
});

it('approves, replacing the previous approved row', function (): void {
    $this->freezeSecond();
    Notification::fake();
    $previous = ModDiscordThread::factory()->approved()->for($this->mod)->create();
    $request = ModDiscordThread::factory()->for($this->mod)->create();

    resolve(ReviewModDiscordThread::class)->execute($this->moderator, $request, Decision::Approve, null);

    expect($request->fresh()->status)->toBe(Status::Approved)
        ->and($request->fresh()->reviewed_by_user_id)->toBe($this->moderator->id)
        ->and($request->fresh()->reviewed_at->equalTo(now()))->toBeTrue()
        ->and($previous->fresh()->status)->toBe(Status::Removed);
});

it('refuses to approve a thread that no longer exists', function (): void {
    $request = ModDiscordThread::factory()->for($this->mod)->create();
    $request->thread->delete();

    expect(fn () => resolve(ReviewModDiscordThread::class)->execute($this->moderator, $request->fresh(), Decision::Approve, null))
        ->toThrow(ValidationException::class);
});

it('requires a reason to deny or revoke', function (Decision $decision, ?string $reason): void {
    $request = ModDiscordThread::factory()->approved()->for($this->mod)->create();

    expect(fn () => resolve(ReviewModDiscordThread::class)->execute($this->moderator, $request, $decision, $reason))
        ->toThrow(ValidationException::class);
})->with([
    'deny without reason' => [Decision::Deny, null],
    'revoke blank' => [Decision::Revoke, '   '],
    'revoke too long' => [Decision::Revoke, str_repeat('a', 1001)],
]);

it('revokes only approved rows', function (): void {
    Notification::fake();
    $pending = ModDiscordThread::factory()->for($this->mod)->create();
    $approved = ModDiscordThread::factory()->approved()->for($this->mod)->create();

    expect(fn () => resolve(ReviewModDiscordThread::class)->execute($this->moderator, $pending, Decision::Revoke, 'Off topic'))
        ->toThrow(ValidationException::class);

    resolve(ReviewModDiscordThread::class)->execute($this->moderator, $approved, Decision::Revoke, 'Off topic');

    expect($approved->fresh()->status)->toBe(Status::Revoked)
        ->and($approved->fresh()->reason)->toBe('Off topic');
});

it('refuses a request that is no longer in the expected status', function (): void {
    $request = ModDiscordThread::factory()->denied()->for($this->mod)->create();

    expect(fn () => resolve(ReviewModDiscordThread::class)->execute($this->moderator, $request, Decision::Approve, null))
        ->toThrow(ValidationException::class, 'This request was already handled.');
});

it('records the tracking event and notifies the owner', function (Decision $decision, TrackingEventType $event): void {
    Notification::fake();
    $request = $decision === Decision::Revoke
        ? ModDiscordThread::factory()->approved()->for($this->mod)->create()
        : ModDiscordThread::factory()->for($this->mod)->create();

    resolve(ReviewModDiscordThread::class)->execute($this->moderator, $request, $decision, 'Because');

    expect(TrackingEvent::query()->where('event_name', $event->value)->sole()->is_moderation_action)->toBeTrue();
    Notification::assertSentTo($this->owner, ModDiscordThreadDecisionNotification::class);
})->with([
    'approve' => [Decision::Approve, TrackingEventType::DISCORD_THREAD_APPROVED],
    'deny' => [Decision::Deny, TrackingEventType::DISCORD_THREAD_DENIED],
    'revoke' => [Decision::Revoke, TrackingEventType::DISCORD_THREAD_REVOKED],
]);

it('builds the decision notice for an unpublished mod with nobody logged in', function (): void {
    Notification::fake();
    $mod = Mod::factory()->create(['published_at' => null]);
    $request = ModDiscordThread::factory()->for($mod)->create();

    resolve(ReviewModDiscordThread::class)->execute($this->moderator, $request, Decision::Deny, 'Wrong thread');

    Notification::assertSentTo($mod->owner, ModDiscordThreadDecisionNotification::class, function (ModDiscordThreadDecisionNotification $notification) use ($mod): bool {
        // The queue worker gets the notification back from a serialized copy.
        $queued = unserialize(serialize($notification));

        expect(auth()->check())->toBeFalse()
            ->and($queued->toArray($mod->owner))->toBe([
                'status' => 'denied',
                'mod_name' => $mod->name,
                'mod_url' => route('mod.edit', $mod->id),
                'reason' => 'Wrong thread',
            ])
            ->and($queued->toMail($mod->owner)->subject)->toBe('The Discord thread for '.$mod->name.' was denied');

        return true;
    });
});

it('lets the owner withdraw a pending request but not a denied one', function (): void {
    $pending = ModDiscordThread::factory()->for($this->mod)->create();
    $denied = ModDiscordThread::factory()->denied()->for($this->mod)->create();

    resolve(WithdrawModDiscordThread::class)->execute($pending);

    expect($pending->fresh()->status)->toBe(Status::Withdrawn)
        ->and(fn () => resolve(WithdrawModDiscordThread::class)->execute($denied))->toThrow(ValidationException::class);
});

it('ends pending and approved rows when ownership is transferred', function (): void {
    Notification::fake();
    $pending = ModDiscordThread::factory()->for($this->mod)->create();
    $approved = ModDiscordThread::factory()->approved()->for($this->mod)->create();
    $denied = ModDiscordThread::factory()->denied()->for($this->mod)->create();

    resolve(TransferModOwnership::class)->execute(User::factory()->admin()->create(), $this->mod, User::factory()->create(), false, 'Asked', 'Message');

    expect($pending->fresh()->status)->toBe(Status::Removed)
        ->and($approved->fresh()->status)->toBe(Status::Removed)
        ->and($denied->fresh()->status)->toBe(Status::Denied);
});

it('ends pending and approved rows when ownership is cleared', function (): void {
    Notification::fake();
    $pending = ModDiscordThread::factory()->for($this->mod)->create();
    $approved = ModDiscordThread::factory()->approved()->for($this->mod)->create();

    resolve(ClearModOwnership::class)->execute(User::factory()->admin()->create(), $this->mod, false, 'Compromised', 'Message');

    expect($pending->fresh()->status)->toBe(Status::Removed)
        ->and($approved->fresh()->status)->toBe(Status::Removed);
});

it('ends pending and approved rows when a claim is awarded', function (): void {
    $mod = Mod::factory()->create(['owner_id' => null]);
    $pending = ModDiscordThread::factory()->for($mod)->create();
    $approved = ModDiscordThread::factory()->approved()->for($mod)->create();
    $claim = ModClaim::factory()->for($mod)->for(User::factory()->create())->create();

    resolve(ModClaimService::class)->award($claim, ClaimVerificationMethod::Manual);

    expect($pending->fresh()->status)->toBe(Status::Removed)
        ->and($approved->fresh()->status)->toBe(Status::Removed);
});
