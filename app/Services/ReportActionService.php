<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ReportNoteKind;
use App\Enums\ReportStatus;
use App\Enums\TrackingEventType;
use App\Jobs\PostModerationActionToDiscord;
use App\Models\Report;
use App\Models\ReportAction;
use App\Models\ReportNote;
use App\Models\TrackingEvent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Service for managing moderation actions taken on reports.
 */
final readonly class ReportActionService
{
    public function __construct(
        private TrackService $trackService
    ) {}

    /**
     * Take a moderation action in the context of a report.
     *
     * @param  Report  $report  The report being addressed
     * @param  TrackingEventType  $eventType  The type of action being taken
     * @param  Model  $trackable  The model being acted upon
     * @param  callable  $actionCallback  The actual moderation action to perform
     * @param  bool  $resolveReport  Whether to auto-resolve the report
     * @param  array<string, mixed>  $additionalData  Additional data for tracking
     * @param  string|null  $reason  Optional reason for the moderation action
     */
    public function takeAction(
        Report $report,
        TrackingEventType $eventType,
        Model $trackable,
        callable $actionCallback,
        bool $resolveReport = true,
        array $additionalData = [],
        ?string $reason = null
    ): ReportAction {
        return DB::transaction(function () use ($report, $eventType, $trackable, $actionCallback, $resolveReport, $additionalData, $reason): ReportAction {
            // Execute the actual moderation action
            $actionCallback();

            // Create the tracking event synchronously (marked as moderation action)
            $trackingEvent = $this->trackService->eventSync(
                eventType: $eventType,
                trackable: $trackable,
                additionalData: $additionalData,
                isModerationAction: true,
                reason: $reason
            );

            // Link the action to the report
            $reportAction = ReportAction::query()->create([
                'report_id' => $report->id,
                'tracking_event_id' => $trackingEvent->id,
                'moderator_id' => Auth::id(),
            ]);

            if ($resolveReport) {
                $this->closeReport($report, ReportStatus::RESOLVED, (string) $reason);
            }

            return $reportAction;
        });
    }

    /**
     * Close a report, recording the moderator's note on its timeline. The only way a report is closed.
     *
     * Returns null, writing and posting nothing, when the report is no longer pending: someone else closed it first.
     */
    public function closeReport(Report $report, ReportStatus $status, string $note): ?ReportNote
    {
        // loadMissing, never load: content deleted by the resolving action only survives in the loaded model.
        $report->loadMissing('reportable');

        return DB::transaction(function () use ($report, $status, $note): ?ReportNote {
            // Conditional on still being pending, so two closes racing each other can't both land.
            $closed = Report::query()->whereKey($report->id)->where('status', ReportStatus::PENDING)->update(['status' => $status]);

            if ($closed === 0) {
                return null;
            }

            $report->status = $status;
            $report->syncOriginalAttribute('status');

            $closingNote = $report->notes()->create([
                'user_id' => Auth::id(),
                'kind' => ReportNoteKind::from($status->value),
                'body' => $note,
            ]);

            if (filled(config('discord-alerts.webhook_urls.moderation'))) {
                try {
                    dispatch(PostModerationActionToDiscord::forReportClosure($report, $closingNote))->afterCommit();
                } catch (Throwable $throwable) {
                    Log::error('Failed to queue report closure Discord notice', [
                        'report_id' => $report->id,
                        'error' => $throwable->getMessage(),
                    ]);
                }
            }

            return $closingNote;
        });
    }

    /**
     * Link an existing tracking event to a report.
     */
    public function linkExistingAction(
        Report $report,
        TrackingEvent $trackingEvent
    ): ReportAction {
        return ReportAction::query()->create([
            'report_id' => $report->id,
            'tracking_event_id' => $trackingEvent->id,
            'moderator_id' => Auth::id(),
        ]);
    }
}
