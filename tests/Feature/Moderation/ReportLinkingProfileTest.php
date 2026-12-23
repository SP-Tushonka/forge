<?php

declare(strict_types=1);

use App\Enums\ReportStatus;
use App\Enums\TrackingEventType;
use App\Models\Mod;
use App\Models\Report;
use App\Models\User;
use App\Models\UserWarning;
use App\Notifications\UserBannedNotification;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->withoutDefer();
    $this->staff = User::factory()->admin()->create();
    $this->target = User::factory()->create();
    $this->report = Report::factory()->create([
        'reportable_type' => Mod::class,
        'reportable_id' => Mod::factory()->create(['owner_id' => $this->target->id])->id,
        'status' => ReportStatus::PENDING,
    ]);
});

it('bans through BanUser and links only the USER_BAN entry', function (): void {
    Notification::fake();

    Livewire::actingAs($this->staff)
        ->test('user.ban-action', ['user' => $this->target])
        ->set('banDuration', 'permanent')
        ->set('reason', 'Repeated abuse')
        ->set('moderationReportId', $this->report->id)
        ->set('moderationResolveReport', true)
        ->call('ban')
        ->assertHasNoErrors()
        ->assertSet('moderationReportId', null);

    $action = $this->report->actions()->sole();

    expect($action->trackingEvent->event_name)->toBe(TrackingEventType::USER_BAN->value)
        ->and($this->report->actions()->whereHas('trackingEvent', fn ($q) => $q->where('event_name', TrackingEventType::USER_BANNED->value))->exists())->toBeFalse()
        ->and($this->report->fresh()->status)->toBe(ReportStatus::RESOLVED)
        ->and($this->target->fresh()->isBanned())->toBeTrue();

    Notification::assertSentTo($this->target, UserBannedNotification::class);
});

it('requires a reason to resolve the report from the ban modal', function (): void {
    Livewire::actingAs($this->staff)
        ->test('user.ban-action', ['user' => $this->target])
        ->set('banDuration', 'permanent')
        ->set('moderationReportId', $this->report->id)
        ->set('moderationResolveReport', true)
        ->call('ban')
        ->assertHasErrors('reason');

    expect($this->target->fresh()->isBanned())->toBeFalse();
});

it('links an unban', function (): void {
    $this->target->ban(['expired_at' => null]);

    Livewire::actingAs($this->staff)
        ->test('user.ban-action', ['user' => $this->target])
        ->set('reason', 'Appeal accepted')
        ->set('moderationReportId', $this->report->id)
        ->set('moderationResolveReport', true)
        ->call('unban')
        ->assertHasNoErrors();

    expect($this->report->actions()->sole()->trackingEvent->event_name)->toBe(TrackingEventType::USER_UNBAN->value)
        ->and($this->report->fresh()->status)->toBe(ReportStatus::RESOLVED)
        ->and($this->target->fresh()->isBanned())->toBeFalse();
});

it('links both entries when a warning triggers the automatic ban', function (): void {
    Notification::fake();
    UserWarning::factory()->for($this->target)->create();

    Livewire::actingAs($this->staff)
        ->test('user.warn-action', ['user' => $this->target])
        ->set('reason', 'Second offence')
        ->set('userMessage', 'Please follow the rules')
        ->set('moderationReportId', $this->report->id)
        ->set('moderationResolveReport', true)
        ->call('warn')
        ->assertHasNoErrors();

    expect($this->report->actions()->with('trackingEvent')->get()->pluck('trackingEvent.event_name')->all())
        ->toEqualCanonicalizing([TrackingEventType::USER_WARN->value, TrackingEventType::USER_BAN->value])
        ->and($this->report->fresh()->status)->toBe(ReportStatus::RESOLVED);
});
