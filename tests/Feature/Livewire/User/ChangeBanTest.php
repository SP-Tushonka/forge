<?php

declare(strict_types=1);

use App\Enums\ReportStatus;
use App\Enums\TrackingEventType;
use App\Models\Mod;
use App\Models\Report;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Models\UserRole;
use App\Notifications\UserBannedNotification;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

function openChangeBan(User $staff, User $target): Testable
{
    return Livewire::actingAs($staff)->test('user.change-ban')->dispatch('change-ban', userId: $target->id);
}

beforeEach(function (): void {
    Notification::fake();
    $this->withoutDefer();
    $this->freezeSecond();
    $this->staff = User::factory()->admin()->create();
    $this->target = User::factory()->create();
    $this->ban = $this->target->ban(['comment' => 'Spam', 'expired_at' => now()->addDays(7)]);
});

it('opens with the current ban filled in', function (): void {
    openChangeBan($this->staff, $this->target)
        ->assertSet('showModal', true)
        ->assertSet('banDuration', 'keep')
        ->assertSet('banReason', 'Spam')
        ->assertSet('changeReason', '')
        ->assertSee('Change Ban: '.$this->target->name)
        ->assertSee('Currently ends '.now()->addDays(7)->format('F j, Y \a\t g:i A T'))
        ->assertSeeInOrder(['New length, counted from today', 'Keep the current end', '1 Hour', '14 Days', 'Permanent', 'Custom']);
});

it('says when the current ban is permanent', function (): void {
    $this->ban->update(['expired_at' => null]);

    openChangeBan($this->staff, $this->target)->assertSee('This ban is currently permanent.');
});

it('changes the length and reason', function (string $duration, string $amount, string $unit, int $hours): void {
    openChangeBan($this->staff, $this->target)
        ->set(['banDuration' => $duration, 'customBanAmount' => $amount, 'customBanUnit' => $unit])
        ->set(['banReason' => 'Spam and insults', 'changeReason' => 'More reports came in'])
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showModal', false)
        ->assertDispatched('ban-changed');

    expect($this->ban->fresh()->expired_at?->toIso8601String())->toBe(now()->addHours($hours)->toIso8601String())
        ->and($this->ban->fresh()->comment)->toBe('Spam and insults');
})->with([
    'a preset' => ['14_days', '', 'hours', 336],
    'a custom length' => ['custom', '36', 'hours', 36],
    'only the reason' => ['keep', '', 'hours', 168],
]);

it('refuses to save when nothing changed', function (string $duration, ?int $daysLeft): void {
    $this->ban->update(['expired_at' => $daysLeft === null ? null : now()->addDays($daysLeft)]);

    openChangeBan($this->staff, $this->target)
        ->set(['banDuration' => $duration, 'changeReason' => 'No idea'])
        ->call('save')
        ->assertHasErrors(['banDuration'])
        ->assertSee('Pick a new length or change the reason.')
        ->assertSet('showModal', true);

    expect(TrackingEvent::query()->where('event_name', TrackingEventType::USER_BAN_CHANGE->value)->exists())->toBeFalse();
    Notification::assertNothingSent();
})->with([
    'keeping the current end' => ['keep', 7],
    'permanent on a permanent ban' => ['permanent', null],
]);

it('refuses missing reasons and lengths outside the limits', function (array $fields, string $error): void {
    openChangeBan($this->staff, $this->target)
        ->set(['banDuration' => '14_days', 'changeReason' => 'Appeal', ...$fields])
        ->call('save')
        ->assertHasErrors([$error]);

    expect($this->ban->fresh()->expired_at?->toIso8601String())->toBe(now()->addDays(7)->toIso8601String());
})->with([
    'no ban reason' => [['banReason' => ' '], 'banReason'],
    'no staff reason' => [['changeReason' => ' '], 'changeReason'],
    'a staff reason too long for the log' => [['changeReason' => str_repeat('a', 801)], 'changeReason'],
    'over 60 days' => [['banDuration' => 'custom', 'customBanAmount' => '100', 'customBanUnit' => 'days'], 'customBanAmount'],
]);

it('saves the longest reasons it accepts', function (): void {
    openChangeBan($this->staff, $this->target)
        ->set(['banDuration' => '14_days', 'banReason' => str_repeat('b', 1000), 'changeReason' => str_repeat('a', 800)])
        ->call('save')
        ->assertHasNoErrors();

    expect($this->ban->fresh()->comment)->toBe(str_repeat('b', 1000))
        ->and(TrackingEvent::query()->where('event_name', TrackingEventType::USER_BAN_CHANGE->value)->sole()->reason)->toStartWith(str_repeat('a', 800).' (was: ends');
});

it('says so when the ban was lifted while the dialog was open', function (): void {
    $page = openChangeBan($this->staff, $this->target)->set(['banDuration' => '14_days', 'changeReason' => 'Appeal']);

    $this->target->unban();

    $page->call('save')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'This ban has already ended.')
        ->assertDispatched('ban-changed')
        ->assertSet('showModal', false);

    expect($this->target->bans()->exists())->toBeFalse();
    Notification::assertNothingSent();
});

it('does not open for a member whose ban is over', function (): void {
    $this->target->unban();

    openChangeBan($this->staff, $this->target)
        ->assertSet('showModal', false)
        ->assertDispatched('ban-changed');
});

it('links the change to a report and resolves it', function (): void {
    $report = Report::factory()->create([
        'reportable_type' => Mod::class,
        'reportable_id' => Mod::factory()->create(['owner_id' => $this->target->id])->id,
        'status' => ReportStatus::PENDING,
    ]);

    openChangeBan($this->staff, $this->target)
        ->set(['banDuration' => '14_days', 'changeReason' => 'New evidence'])
        ->set(['moderationReportId' => $report->id, 'moderationResolveReport' => true])
        ->call('save')
        ->assertHasNoErrors();

    expect($report->actions()->sole()->trackingEvent->event_name)->toBe(TrackingEventType::USER_BAN_CHANGE->value)
        ->and($report->fresh()->status)->toBe(ReportStatus::RESOLVED)
        ->and($report->notes()->sole()->body)->toBe('New evidence');

    Notification::assertSentToTimes($this->target, UserBannedNotification::class, 1);
});

it('is forbidden for someone who may not ban the member', function (): void {
    openChangeBan(User::factory()->moderator()->create(), $this->target)->assertForbidden();

    $page = openChangeBan($this->staff, $this->target)->set(['banDuration' => '1_hour', 'changeReason' => 'Appeal']);
    $this->target->assignRole(UserRole::query()->firstWhere('name', 'Staff'));

    $page->call('save')->assertForbidden();

    expect($this->ban->fresh()->comment)->toBe('Spam')
        ->and($this->ban->fresh()->expired_at?->toIso8601String())->toBe(now()->addDays(7)->toIso8601String());
});

it('starts clean for the next member', function (): void {
    $next = User::factory()->create();
    $next->ban(['comment' => 'Insults']);

    openChangeBan($this->staff, $this->target)
        ->set(['banDuration' => 'custom', 'customBanAmount' => '100', 'customBanUnit' => 'days', 'changeReason' => 'Appeal'])
        ->set(['moderationReportId' => 1, 'moderationResolveReport' => true])
        ->call('save')
        ->assertHasErrors(['customBanAmount'])
        ->dispatch('change-ban', userId: $next->id)
        ->assertHasNoErrors()
        ->assertSet('banDuration', 'keep')
        ->assertSet('customBanAmount', '')
        ->assertSet('banReason', 'Insults')
        ->assertSet('changeReason', '')
        ->assertSet('moderationReportId', null)
        ->assertSet('moderationResolveReport', false);
});
