<?php

declare(strict_types=1);

use App\Enums\ReportNoteKind;
use App\Enums\ReportStatus;
use App\Enums\TrackingEventType;
use App\Models\Mod;
use App\Models\ModList;
use App\Models\Report;
use App\Models\ReportAction;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Services\ReportActionService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->service = resolve(ReportActionService::class);
    $this->adminUser = User::factory()->admin()->create();
});

it('can take an action and link it to a report', function (): void {
    $this->actingAs($this->adminUser);

    $reporter = User::factory()->create();
    $mod = Mod::factory()->create();

    $report = Report::factory()->create([
        'reporter_id' => $reporter->id,
        'reportable_type' => Mod::class,
        'reportable_id' => $mod->id,
        'status' => ReportStatus::PENDING,
    ]);

    $reportAction = $this->service->takeAction(
        report: $report,
        eventType: TrackingEventType::MOD_DISABLE,
        trackable: $mod,
        actionCallback: fn () => $mod->update(['disabled' => true]),
        resolveReport: true,
        reason: 'Test reason',
    );

    $note = $report->notes()->sole();

    expect($reportAction)->toBeInstanceOf(ReportAction::class)
        ->and($reportAction->report_id)->toBe($report->id)
        ->and($reportAction->moderator_id)->toBe($this->adminUser->id)
        ->and($reportAction->trackingEvent->reason)->toBe('Test reason')
        ->and($mod->fresh()->disabled)->toBeTrue()
        ->and($report->fresh()->status)->toBe(ReportStatus::RESOLVED)
        ->and($note->kind)->toBe(ReportNoteKind::RESOLVED)
        ->and($note->body)->toBe('Test reason')
        ->and($note->user_id)->toBe($this->adminUser->id);
});

it('can take an action without resolving the report', function (): void {
    $this->actingAs($this->adminUser);

    $reporter = User::factory()->create();
    $mod = Mod::factory()->create();

    $report = Report::factory()->create([
        'reporter_id' => $reporter->id,
        'reportable_type' => Mod::class,
        'reportable_id' => $mod->id,
        'status' => ReportStatus::PENDING,
    ]);

    $this->service->takeAction(
        report: $report,
        eventType: TrackingEventType::MOD_DISABLE,
        trackable: $mod,
        actionCallback: fn () => $mod->update(['disabled' => true]),
        resolveReport: false,
    );

    expect($report->fresh()->status)->toBe(ReportStatus::PENDING)
        ->and($report->notes()->count())->toBe(0);
});

it('closes a report with a closing entry', function (ReportStatus $status): void {
    $this->actingAs($this->adminUser);
    $report = Report::factory()->create(['reportable_type' => Mod::class, 'reportable_id' => Mod::factory()->create()->id]);

    $note = $this->service->closeReport($report, $status, 'Handled.');

    expect($report->fresh()->status)->toBe($status)
        ->and($report->notes()->count())->toBe(1)
        ->and($note->kind)->toBe(ReportNoteKind::from($status->value))
        ->and($note->body)->toBe('Handled.')
        ->and($note->user_id)->toBe($this->adminUser->id);
})->with([ReportStatus::RESOLVED, ReportStatus::DISMISSED]);

it('can link an existing tracking event to a report', function (): void {
    $this->actingAs($this->adminUser);

    $reporter = User::factory()->create();
    $mod = Mod::factory()->create();

    $report = Report::factory()->create([
        'reporter_id' => $reporter->id,
        'reportable_type' => Mod::class,
        'reportable_id' => $mod->id,
        'status' => ReportStatus::PENDING,
    ]);

    $trackingEvent = TrackingEvent::factory()->create([
        'event_name' => TrackingEventType::MOD_DISABLE->value,
        'visitor_id' => $this->adminUser->id,
        'visitable_type' => Mod::class,
        'visitable_id' => $mod->id,
    ]);

    $reportAction = $this->service->linkExistingAction(
        report: $report,
        trackingEvent: $trackingEvent,
    );

    expect($reportAction)->toBeInstanceOf(ReportAction::class)
        ->and($reportAction->report_id)->toBe($report->id)
        ->and($reportAction->tracking_event_id)->toBe($trackingEvent->id)
        ->and($reportAction->moderator_id)->toBe($this->adminUser->id);
});

it('creates tracking event when taking action', function (): void {
    $this->actingAs($this->adminUser);

    $reporter = User::factory()->create();
    $mod = Mod::factory()->create();

    $report = Report::factory()->create([
        'reporter_id' => $reporter->id,
        'reportable_type' => Mod::class,
        'reportable_id' => $mod->id,
        'status' => ReportStatus::PENDING,
    ]);

    $initialEventCount = TrackingEvent::query()->count();

    $this->service->takeAction(
        report: $report,
        eventType: TrackingEventType::MOD_DISABLE,
        trackable: $mod,
        actionCallback: fn (): null => null,
    );

    expect(TrackingEvent::query()->count())->toBe($initialEventCount + 1);

    $event = TrackingEvent::query()->latest()->first();
    expect($event->event_name)->toBe(TrackingEventType::MOD_DISABLE->value)
        ->and($event->visitable_type)->toBe(Mod::class)
        ->and($event->visitable_id)->toBe($mod->id);
});

it('leaves a report closed in the meantime alone', function (): void {
    $this->actingAs($this->adminUser);
    $report = Report::factory()->create(['reportable_type' => Mod::class, 'reportable_id' => Mod::factory()->create()->id]);
    $stale = Report::query()->findOrFail($report->id);

    $this->service->closeReport($report, ReportStatus::DISMISSED, 'First');
    $second = $this->service->closeReport($stale, ReportStatus::RESOLVED, 'Second');

    expect($second)->toBeNull()
        ->and($report->fresh()->status)->toBe(ReportStatus::DISMISSED)
        ->and($report->notes()->pluck('body')->all())->toBe(['First']);
});

it('keeps the action but skips the close when the report is already closed', function (): void {
    $this->actingAs($this->adminUser);
    $mod = Mod::factory()->create();
    $report = Report::factory()->dismissed()->create(['reportable_type' => Mod::class, 'reportable_id' => $mod->id]);

    $this->service->takeAction(
        report: $report,
        eventType: TrackingEventType::MOD_DISABLE,
        trackable: $mod,
        actionCallback: fn () => $mod->update(['disabled' => true]),
        resolveReport: true,
        reason: 'Late action',
    );

    expect($mod->fresh()->disabled)->toBeTrue()
        ->and($report->actions()->count())->toBe(1)
        ->and($report->fresh()->status)->toBe(ReportStatus::DISMISSED)
        ->and($report->notes()->count())->toBe(0);
});

describe('staff discord', function (): void {
    beforeEach(function (): void {
        config([
            'queue.default' => 'sync',
            'discord-alerts.webhook_urls.moderation' => 'https://discord.com/api/webhooks/test-moderation',
        ]);
        Http::fake(['discord.com/*' => Http::response('', 204)]);

        $this->actingAs($this->adminUser);
        $this->report = Report::factory()->create(['reportable_type' => Mod::class, 'reportable_id' => Mod::factory()->create()->id]);
    });

    it('posts a closed report to the moderation webhook', function (): void {
        $this->service->closeReport($this->report, ReportStatus::RESOLVED, 'Handled.');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->data()['embeds'][0]['title'] === "Report #{$this->report->id} resolved");
    });

    it('posts nothing when the report was already closed', function (): void {
        $stale = Report::query()->findOrFail($this->report->id);

        $this->service->closeReport($this->report, ReportStatus::RESOLVED, 'Handled.');
        $this->service->closeReport($stale, ReportStatus::DISMISSED, 'Again.');

        Http::assertSentCount(1);
    });

    it('posts nothing for a closed report without a webhook', function (): void {
        config(['discord-alerts.webhook_urls.moderation' => null]);

        $this->service->closeReport($this->report, ReportStatus::RESOLVED, 'Handled.');

        Http::assertNothingSent();
    });

    it('posts nothing when the close rolls back', function (): void {
        try {
            DB::transaction(function (): void {
                $this->service->closeReport($this->report, ReportStatus::DISMISSED, 'Handled.');

                throw new RuntimeException('Outer work failed');
            });
        } catch (RuntimeException) {
        }

        Http::assertNothingSent();
        expect($this->report->notes()->count())->toBe(0);
    });

    it('keeps the name of a mod list deleted by the resolving action', function (): void {
        $list = ModList::factory()->public()->create(['title' => 'Deletable List']);
        $report = Report::factory()->create(['reportable_type' => ModList::class, 'reportable_id' => $list->id]);
        $report = Report::query()->with('reportable')->findOrFail($report->id);

        $this->service->takeAction(
            report: $report,
            eventType: TrackingEventType::MOD_LIST_DELETE,
            trackable: $list,
            actionCallback: fn () => $list->delete(),
            resolveReport: true,
            reason: 'Spam list',
        );

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request->data()['embeds'][0]['title'] === "Report #{$report->id} resolved"
            && str_contains((string) json_encode($request->data()), 'Deletable List'));
    });
});
