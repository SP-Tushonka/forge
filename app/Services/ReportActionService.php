<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ReportNoteKind;
use App\Enums\ReportStatus;
use App\Enums\TrackingEventType;
use App\Jobs\PostModerationActionToDiscord;
use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\Comment;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\Report;
use App\Models\ReportAction;
use App\Models\ReportNote;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Support\DataTransferObjects\ReportLinkResult;
use App\Support\ModerationReportLink;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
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
     * Run a moderation action with every moderation tracking event it writes linked to the picked report, then
     * optionally resolve the report. Returns null when no report is picked.
     */
    public function linkWhile(?int $reportId, bool $resolve, string $closingNote, callable $action): ?ReportLinkResult
    {
        if ($reportId === null) {
            $action();

            return null;
        }

        // Eager-load so content the action deletes survives into closeReport.
        $report = Report::with('reportable')->find($reportId);

        if (! $report instanceof Report) {
            throw ValidationException::withMessages(['moderationReportId' => 'The selected report no longer exists.']);
        }

        Gate::authorize('update', $report);

        if ($resolve && mb_trim($closingNote) === '') {
            throw ValidationException::withMessages(['reason' => 'A reason is required to resolve the report.']);
        }

        $link = resolve(ModerationReportLink::class);
        $link->report = $report;
        $link->linked = 0;

        try {
            $action();
            $linked = $link->linked;
        } finally {
            $link->report = null;
            $link->linked = 0;
        }

        $closedMeanwhile = false;

        if ($resolve && $linked > 0) {
            $closedMeanwhile = ! $this->closeReport($report, ReportStatus::RESOLVED, $closingNote) instanceof ReportNote;
        }

        return new ReportLinkResult($linked, $closedMeanwhile);
    }

    /**
     * Pending reports for the picker: ones about the target (or content tied to it) first, newest first within each group.
     *
     * @return Collection<int, Report>
     */
    public function pendingReportsFor(?Model $target): Collection
    {
        $pending = self::pendingReports();

        if (! $target instanceof Model) {
            return $pending->values();
        }

        [$related, $other] = $pending->partition(fn (Report $report): bool => $this->isRelated($report, $target));

        return $related->concat($other)->values();
    }

    /**
     * Link an existing tracking event to a report. An existing link is kept: check wasRecentlyCreated.
     */
    public function linkExistingAction(
        Report $report,
        TrackingEvent $trackingEvent
    ): ReportAction {
        return ReportAction::query()->firstOrCreate(
            ['report_id' => $report->id, 'tracking_event_id' => $trackingEvent->id],
            ['moderator_id' => Auth::id()],
        );
    }

    /**
     * Move a tracking event's link from one report to another, noting it on both timelines.
     *
     * @throws ModelNotFoundException When the event is no longer linked to $from.
     */
    public function moveAction(TrackingEvent $trackingEvent, Report $from, Report $to): void
    {
        DB::transaction(function () use ($trackingEvent, $from, $to): void {
            ReportAction::query()
                ->where('report_id', $from->id)
                ->where('tracking_event_id', $trackingEvent->id)
                ->firstOrFail()
                ->delete();

            $this->linkExistingAction($to, $trackingEvent);

            $subject = sprintf('action "%s" (#%d)', $trackingEvent->event_display_name, $trackingEvent->id);

            $from->notes()->create([
                'user_id' => Auth::id(),
                'kind' => ReportNoteKind::UPDATE,
                'body' => sprintf('Moved %s to Report #%d.', $subject, $to->id),
            ]);
            $to->notes()->create([
                'user_id' => Auth::id(),
                'kind' => ReportNoteKind::UPDATE,
                'body' => sprintf('Moved %s here from Report #%d.', $subject, $from->id),
            ]);
        });
    }

    /**
     * Static so once() keys on its own singleton: this service is transient, so a per-instance memo never hits.
     *
     * @return Collection<int, Report>
     */
    private static function pendingReports(): Collection
    {
        return once(fn (): Collection => Report::query()
            ->where('status', ReportStatus::PENDING)
            ->with([
                'reporter',
                'reportable' => fn (MorphTo $morph) => $morph->morphWith([Comment::class => ['user']]),
            ])
            ->latest()
            ->latest('id')
            ->get());
    }

    private function isRelated(Report $report, Model $target): bool
    {
        $reportable = $report->reportable;

        if (! $reportable instanceof Model) {
            return false;
        }

        if ($reportable->is($target)) {
            return true;
        }

        return match (true) {
            $target instanceof ModVersion => $reportable instanceof Mod && $reportable->is($target->mod),
            $target instanceof ModVersionBuild => $reportable instanceof Mod && $reportable->is($target->modVersion?->mod),
            $target instanceof AddonVersion => $reportable instanceof Addon && $reportable->is($target->addon),
            $target instanceof Addon => $reportable instanceof Mod && $reportable->is($target->mod),
            $target instanceof User => (($reportable instanceof Mod || $reportable instanceof Addon) && $reportable->owner_id === $target->id)
                || ($reportable instanceof Comment && $reportable->user_id === $target->id),
            default => false,
        };
    }
}
