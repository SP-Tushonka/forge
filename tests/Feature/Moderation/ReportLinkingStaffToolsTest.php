<?php

declare(strict_types=1);

use App\Enums\ReportStatus;
use App\Enums\TrackingEventType;
use App\Models\Mod;
use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->staff = User::factory()->admin()->create();
    $this->actingAs($this->staff);
});

it('links a user tool action', function (): void {
    Notification::fake();

    $target = User::factory()->create();
    $report = pendingReportOn($target);

    Livewire::test('admin.staff-tools.user-tool', ['userId' => $target->id])
        ->call('confirm', 'lockAccount')
        ->set('reason', 'Compromised account')
        ->set('moderationReportId', $report->id)
        ->set('moderationResolveReport', true)
        ->call('runAction')
        ->assertHasNoErrors()
        ->assertSet('moderationReportId', null)
        ->assertSet('moderationResolveReport', false);

    expect($report->actions()->sole()->trackingEvent->event_name)->toBe(TrackingEventType::USER_ACCOUNT_LOCK->value)
        ->and($report->fresh()->status)->toBe(ReportStatus::RESOLVED);
});

it('links a mod tool details save', function (): void {
    $mod = Mod::factory()->create();
    $report = pendingReportOn($mod);

    Livewire::test('admin.staff-tools.mod-tool', ['modId' => $mod->id])
        ->set('reason', 'Fixed the teaser')
        ->set('moderationReportId', $report->id)
        ->call('saveDetails')
        ->assertHasNoErrors()
        ->assertSet('moderationReportId', null);

    expect($report->actions()->sole()->trackingEvent->event_name)->toBe(TrackingEventType::MOD_EDIT->value)
        ->and($report->fresh()->status)->toBe(ReportStatus::PENDING);
});

it('links an ownership transfer', function (): void {
    Notification::fake();

    $previous = User::factory()->create();
    $next = User::factory()->create();
    $mod = Mod::factory()->recycle($previous)->create();
    $report = pendingReportOn($mod);

    Livewire::test('admin.staff-tools.mod-tool', ['modId' => $mod->id])
        ->call('selectNewOwner', $next->id)
        ->set('ownershipReason', 'Original author asked us to')
        ->set('ownershipUserMessage', 'Message')
        ->set('moderationReportId', $report->id)
        ->set('moderationResolveReport', true)
        ->call('transferOwnership')
        ->assertHasNoErrors()
        ->assertSet('moderationReportId', null);

    expect($mod->fresh()->owner_id)->toBe($next->id)
        ->and($report->actions()->count())->toBe(1)
        ->and($report->fresh()->status)->toBe(ReportStatus::RESOLVED);
});
