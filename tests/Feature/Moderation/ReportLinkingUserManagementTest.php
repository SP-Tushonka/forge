<?php

declare(strict_types=1);

use App\Enums\ReportStatus;
use App\Enums\TrackingEventType;
use App\Models\Report;
use App\Models\User;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
});

it('links a ban and an unban', function (): void {
    $user = User::factory()->create();
    $report = pendingReportOn($user);

    Livewire::test('pages::admin.user-management')
        ->call('showBanUser', $user->id)
        ->set('banDuration', '24_hours')
        ->set('banReason', 'Spam')
        ->set('moderationReportId', $report->id)
        ->call('banUser')
        ->assertHasNoErrors()
        ->assertSet('moderationReportId', null);

    expect($report->actions()->sole()->trackingEvent->event_name)->toBe(TrackingEventType::USER_BAN->value)
        ->and($report->fresh()->status)->toBe(ReportStatus::PENDING);

    Livewire::test('pages::admin.user-management')
        ->call('showUnbanUser', $user->id)
        ->set('unbanReason', 'Appeal accepted')
        ->set('moderationReportId', $report->id)
        ->set('moderationResolveReport', true)
        ->call('unbanUser')
        ->assertHasNoErrors();

    expect($report->actions()->count())->toBe(2)
        ->and($report->fresh()->status)->toBe(ReportStatus::RESOLVED);
});

it('keeps the report across IP toggles and clears Resolve after resolving', function (): void {
    $user = User::factory()->create();
    $report = pendingReportOn($user);

    Livewire::test('pages::admin.user-management')
        ->call('showUserIpAddresses', $user->id)
        ->set('ipBanReason', 'Harassment')
        ->set('moderationReportId', $report->id)
        ->set('moderationResolveReport', true)
        ->call('toggleIpBan', '203.0.113.5')
        ->assertHasNoErrors()
        ->assertSet('moderationResolveReport', false)
        ->assertSet('moderationReportId', $report->id)
        ->call('toggleIpBan', '203.0.113.6')
        ->assertHasNoErrors()
        ->assertSet('moderationReportId', $report->id);

    expect($report->actions()->count())->toBe(2)
        ->and($report->fresh()->status)->toBe(ReportStatus::RESOLVED);
});

it('shows the picked report in the picker after it is resolved', function (): void {
    $this->actingAs(User::factory()->moderator()->create());
    $report = Report::factory()->create(['status' => ReportStatus::RESOLVED]);

    $html = Blade::render('<x-moderation.report-picker :selected="$id" />', ['id' => $report->id]);

    expect($html)->toContain('#'.$report->id);
});
