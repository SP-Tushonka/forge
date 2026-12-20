<?php

declare(strict_types=1);

use App\Enums\ReportNoteKind;
use App\Enums\ReportStatus;
use App\Enums\TrackingEventType;
use App\Facades\Track;
use App\Models\Addon;
use App\Models\Comment;
use App\Models\Mod;
use App\Models\ModList;
use App\Models\Report;
use App\Models\ReportAction;
use App\Models\ReportNote;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Notifications\ReportSubmittedNotification;
use App\Notifications\UserBannedNotification;
use App\Services\ModeratorChatService;
use App\Services\ReportActionService;
use App\Support\DataTransferObjects\ReportLinkResult;
use Carbon\CarbonInterface;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Pagination\LengthAwarePaginator as BaseLengthAwarePaginator;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Session;
use Livewire\Attributes\Validate;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts::base')] class extends Component
{
    use AuthorizesRequests;
    use WithPagination;

    /** Filter to show only unresolved reports */
    #[Session(key: 'report_centre_filter_unresolved')]
    public bool $filterUnresolved = true;

    /** Filter by report ID */
    public string $filterReportId = '';

    /** Filter by reporter username */
    public string $filterReporterUsername = '';

    /** The ID of the report being acted upon */
    public int $activeReportId = 0;

    /** The action type being taken */
    public string $selectedAction = '';

    /** Moderator's reason for the action */
    #[Validate('required|string|max:1000')]
    public string $actionNote = '';

    /** The message the content's authors receive from Moderator */
    public string $actionUserMessage = '';

    /** Whether the action modal is visible */
    public bool $showActionModal = false;

    /** Ban duration for user bans */
    #[Validate('required_if:selectedAction,ban_user|string|in:1_hour,24_hours,7_days,30_days,permanent')]
    public string $banDuration = '24_hours';

    /** Whether to resolve the report after taking action */
    public bool $resolveAfterAction = false;

    /** Whether the link existing action modal is visible */
    public bool $showLinkActionModal = false;

    /** The tracking event ID to link */
    public int $selectedTrackingEventId = 0;

    /** The report the note modal is writing to */
    public int $noteReportId = 0;

    /** update, resolved or dismissed */
    public string $noteKind = '';

    /** Deliberately no #[Validate]: executeAction() validates every attribute rule through getRules(). */
    public string $noteBody = '';

    public bool $showNoteModal = false;

    /**
     * Handle the component's mounting process.
     */
    public function mount(): void
    {
        $this->authorize('viewAny', Report::class);
    }

    /**
     * Retrieve a paginated list of reports with associated relationships.
     *
     * @return BaseLengthAwarePaginator<int, Report>
     */
    #[Computed]
    public function reports(): BaseLengthAwarePaginator
    {
        return Report::with(['reporter', 'reportable', 'assignee', 'actions.trackingEvent', 'actions.moderator', 'notes.user'])
            ->when($this->filterUnresolved, fn (Builder $query) => $query->where('status', ReportStatus::PENDING))
            ->when($this->filterReportId !== '', fn (Builder $query) => $query->where('id', (int) $this->filterReportId))
            ->when($this->filterReporterUsername !== '', fn (Builder $query) => $query->whereHas('reporter', fn (Builder $q) => $q->whereLike('name', '%'.$this->filterReporterUsername.'%')))
            ->latest()
            ->paginate(10, pageName: 'reports-page');
    }

    /**
     * Reset pagination when the filter changes.
     */
    public function updatedFilterUnresolved(): void
    {
        $this->resetPage(pageName: 'reports-page');
    }

    public function updatedFilterReportId(): void
    {
        $this->resetPage(pageName: 'reports-page');
    }

    public function updatedFilterReporterUsername(): void
    {
        $this->resetPage(pageName: 'reports-page');
    }

    /**
     * Clear all search filters.
     */
    public function clearFilters(): void
    {
        $this->filterReportId = '';
        $this->filterReporterUsername = '';
        $this->resetPage(pageName: 'reports-page');
    }

    /**
     * Get the count of pending reports.
     */
    #[Computed]
    public function pendingReportsCount(): int
    {
        return Report::query()->where('status', ReportStatus::PENDING)->count();
    }

    /**
     * Get recent moderation actions for linking.
     *
     * Excludes actions that are already linked to the active report.
     *
     * @return Collection<int, TrackingEvent>
     */
    #[Computed]
    public function recentModerationActions(): Collection
    {
        $moderationEventNames = collect(TrackingEventType::moderationActions())->map(fn (TrackingEventType $type): string => $type->value)->all();

        $query = TrackingEvent::query()
            ->whereIn('event_name', $moderationEventNames)
            ->where('visitor_id', auth()->id())
            ->where('created_at', '>=', now()->subDays(7));

        // Exclude actions already linked to the active report
        if ($this->activeReportId !== 0) {
            $linkedEventIds = ReportAction::query()->where('report_id', $this->activeReportId)->pluck('tracking_event_id')->toArray();

            if (count($linkedEventIds) > 0) {
                $query->whereNotIn('id', $linkedEventIds);
            }
        }

        return $query->with('visitable')->latest()->limit(20)->get();
    }

    /**
     * Whether the action modal asks for a User Message.
     */
    #[Computed]
    public function showActionUserMessage(): bool
    {
        $report = $this->activeReportId === 0 ? null : Report::with('reportable')->find($this->activeReportId);

        return $report instanceof Report && $this->actionMessageRecipients($report)->isNotEmpty();
    }

    /**
     * Assign the report to the current user.
     */
    public function pickUp(int $reportId): void
    {
        $report = Report::query()->findOrFail($reportId);
        $this->authorize('update', $report);

        $report->update(['assignee_id' => auth()->id()]);

        // Mark any unread notifications for this report as read for the current user
        $this->markReportNotificationsAsRead($report);

        $this->dispatch('$refresh');
    }

    /**
     * Release the report assignment.
     */
    public function release(int $reportId): void
    {
        $report = Report::query()->findOrFail($reportId);
        $this->authorize('update', $report);

        $report->update(['assignee_id' => null]);

        $this->dispatch('$refresh');
    }

    /**
     * Open the action modal for a specific report and action type.
     */
    public function openActionModal(int $reportId, string $action): void
    {
        $this->activeReportId = $reportId;
        $this->selectedAction = $action;
        $this->actionNote = '';
        $this->actionUserMessage = '';
        $this->banDuration = '24_hours';
        $this->resolveAfterAction = false;
        $this->showActionModal = true;
    }

    /**
     * Open the modal to link an existing action to a report.
     */
    public function openLinkActionModal(int $reportId): void
    {
        $this->activeReportId = $reportId;
        $this->selectedTrackingEventId = 0;
        $this->actionNote = '';
        $this->showLinkActionModal = true;
    }

    /**
     * Link an existing tracking event to a report.
     */
    public function linkExistingAction(): void
    {
        $report = Report::query()->findOrFail($this->activeReportId);
        $this->authorize('update', $report);

        if ($this->selectedTrackingEventId === 0) {
            Flux::toast(text: 'Please select an action to link.', variant: 'danger');

            return;
        }

        $trackingEvent = TrackingEvent::query()->findOrFail($this->selectedTrackingEventId);

        $service = resolve(ReportActionService::class);
        $linked = $service->linkExistingAction($report, $trackingEvent);

        $this->showLinkActionModal = false;
        $this->reset(['activeReportId', 'selectedTrackingEventId', 'actionNote']);

        if ($linked->wasRecentlyCreated) {
            Flux::toast(text: 'Action linked to report.');
        } else {
            Flux::toast(text: sprintf(ReportLinkResult::ALREADY_LINKED, $report->id), variant: 'warning');
        }
        $this->dispatch('$refresh');
    }

    /**
     * Detach an action from a report.
     */
    public function detachAction(int $reportActionId): void
    {
        $reportAction = ReportAction::query()->findOrFail($reportActionId);
        $this->authorize('update', $reportAction->report);

        $reportAction->delete();

        Flux::toast(text: 'Action detached from report.');
        $this->dispatch('$refresh');
    }

    /**
     * Execute the selected moderation action.
     */
    public function executeAction(): void
    {
        $report = Report::with('reportable')->findOrFail($this->activeReportId);
        $this->authorize('update', $report);

        // Captured before the action, which may delete the content
        $recipients = $this->actionMessageRecipients($report);

        /** @var array<string, mixed> $rules */
        $rules = $this->getRules();

        if ($recipients->isNotEmpty()) {
            $rules['actionUserMessage'] = 'required|string|max:1000';
        }

        $this->validate($rules);

        $reportAction = match ($this->selectedAction) {
            'ban_user' => $this->executeBanUser($report),
            'unban_user' => $this->executeUnbanUser($report),
            'disable_mod' => $this->executeDisableMod($report),
            'enable_mod' => $this->executeEnableMod($report),
            'disable_addon' => $this->executeDisableAddon($report),
            'enable_addon' => $this->executeEnableAddon($report),
            'delete_comment' => $this->executeDeleteComment($report),
            'restore_comment' => $this->executeRestoreComment($report),
            'disable_mod_list' => $this->executeDisableModList($report),
            'enable_mod_list' => $this->executeEnableModList($report),
            'delete_mod_list' => $this->executeDeleteModList($report),
            default => null,
        };

        // Posted after the action's transaction has committed
        $subject = $report->reportable;

        if ($reportAction instanceof ReportAction && $subject instanceof Model && $recipients->isNotEmpty()) {
            resolve(ModeratorChatService::class)->postActionEntry($reportAction->trackingEvent, $subject, $this->actionUserMessage, $recipients);
        }

        $this->showActionModal = false;
        $this->reset(['activeReportId', 'actionNote', 'actionUserMessage', 'selectedAction', 'banDuration', 'resolveAfterAction']);

        Flux::toast(text: 'Action taken and linked to report.');
        $this->dispatch('$refresh');
    }

    /**
     * Open the modal for adding an update to, resolving or dismissing a report.
     */
    public function openNoteModal(int $reportId, string $kind): void
    {
        $this->noteReportId = $reportId;
        $this->noteKind = $kind;
        $this->noteBody = '';
        $this->showNoteModal = true;
    }

    /**
     * Save the note modal: an update on an open report, or the note that closes it.
     */
    public function saveNote(): void
    {
        $this->validate([
            'noteBody' => 'required|string|max:1000',
            'noteKind' => 'required|in:update,resolved,dismissed',
        ]);

        $report = Report::query()->findOrFail($this->noteReportId);

        if ($report->status !== ReportStatus::PENDING) {
            $this->warnClosedMeanwhile();

            return;
        }

        if ($this->noteKind === ReportNoteKind::UPDATE->value) {
            $this->authorize('addUpdate', $report);

            $report->notes()->create(['user_id' => auth()->id(), 'kind' => ReportNoteKind::UPDATE, 'body' => $this->noteBody]);
            Flux::toast(text: 'Update added.');
        } else {
            $this->authorize('update', $report);

            $status = ReportStatus::from($this->noteKind);

            if (! resolve(ReportActionService::class)->closeReport($report, $status, $this->noteBody) instanceof ReportNote) {
                $this->warnClosedMeanwhile();

                return;
            }

            Flux::toast(text: sprintf('Report %s.', $status->value));
        }

        $this->closeNoteModal();
        $this->dispatch('$refresh');
    }

    /**
     * Mark the specified report as unresolved (back to pending), recording the reopen on its timeline.
     */
    public function markAsUnresolved(int $reportId): void
    {
        $report = Report::query()->findOrFail($reportId);
        $this->authorize('unresolve', $report);

        if ($report->status === ReportStatus::PENDING) {
            return;
        }

        DB::transaction(function () use ($report): void {
            $report->update(['status' => ReportStatus::PENDING]);
            $report->notes()->create(['user_id' => auth()->id(), 'kind' => ReportNoteKind::REOPENED]);
        });

        $this->dispatch('$refresh');
    }

    /**
     * Delete a specific report by its ID.
     */
    public function deleteReport(int $reportId): void
    {
        $report = Report::query()->findOrFail($reportId);
        $this->authorize('delete', $report);

        $report->delete();

        $this->dispatch('$refresh');
    }

    /**
     * Execute a user ban action.
     */
    private function executeBanUser(Report $report): ReportAction
    {
        $user = $this->getUserToBan($report);
        $this->authorize('ban', $user);

        $service = resolve(ReportActionService::class);

        return $service->takeAction(
            report: $report,
            eventType: TrackingEventType::USER_BAN,
            trackable: $user,
            actionCallback: function () use ($user): void {
                $attributes = [
                    'created_by_type' => User::class,
                    'created_by_id' => auth()->id(),
                    'comment' => $this->actionNote ?: null,
                ];

                if ($this->banDuration !== 'permanent') {
                    $attributes['expired_at'] = $this->getExpirationDate();
                }

                $ban = $user->ban($attributes);
                $user->notify(new UserBannedNotification($ban));

                // Also track from the banned user's perspective
                Track::event(TrackingEventType::USER_BANNED, $user);
            },
            resolveReport: $this->resolveAfterAction,
            reason: $this->actionNote ?: null,
        );
    }

    /**
     * Execute a user unban action.
     */
    private function executeUnbanUser(Report $report): ReportAction
    {
        $user = $this->getUserToBan($report);
        $this->authorize('unban', $user);

        $service = resolve(ReportActionService::class);

        return $service->takeAction(
            report: $report,
            eventType: TrackingEventType::USER_UNBAN,
            trackable: $user,
            actionCallback: function () use ($user): void {
                $user->unban();

                // Also track from the unbanned user's perspective
                Track::event(TrackingEventType::USER_UNBANNED, $user);
            },
            resolveReport: $this->resolveAfterAction,
            reason: $this->actionNote ?: null,
        );
    }

    /**
     * Execute a mod disable action.
     */
    private function executeDisableMod(Report $report): ?ReportAction
    {
        $mod = $report->reportable;

        if (! $mod instanceof Mod) {
            return null;
        }

        $this->authorize('disable', $mod);

        $service = resolve(ReportActionService::class);

        return $service->takeAction(report: $report, eventType: TrackingEventType::MOD_DISABLE, trackable: $mod, actionCallback: fn () => $mod->update(['disabled' => true]), resolveReport: $this->resolveAfterAction, reason: $this->actionNote ?: null);
    }

    /**
     * Execute an addon disable action.
     */
    private function executeDisableAddon(Report $report): ?ReportAction
    {
        $addon = $report->reportable;

        if (! $addon instanceof Addon) {
            return null;
        }

        $this->authorize('disable', $addon);

        $service = resolve(ReportActionService::class);

        return $service->takeAction(report: $report, eventType: TrackingEventType::ADDON_DISABLE, trackable: $addon, actionCallback: fn () => $addon->update(['disabled' => true]), resolveReport: $this->resolveAfterAction, reason: $this->actionNote ?: null);
    }

    /**
     * Execute a mod enable action.
     */
    private function executeEnableMod(Report $report): ?ReportAction
    {
        $mod = $report->reportable;

        if (! $mod instanceof Mod) {
            return null;
        }

        $this->authorize('disable', $mod);

        $service = resolve(ReportActionService::class);

        return $service->takeAction(report: $report, eventType: TrackingEventType::MOD_ENABLE, trackable: $mod, actionCallback: fn () => $mod->update(['disabled' => false]), resolveReport: $this->resolveAfterAction, reason: $this->actionNote ?: null);
    }

    /**
     * Execute an addon enable action.
     */
    private function executeEnableAddon(Report $report): ?ReportAction
    {
        $addon = $report->reportable;

        if (! $addon instanceof Addon) {
            return null;
        }

        $this->authorize('disable', $addon);

        $service = resolve(ReportActionService::class);

        return $service->takeAction(report: $report, eventType: TrackingEventType::ADDON_ENABLE, trackable: $addon, actionCallback: fn () => $addon->update(['disabled' => false]), resolveReport: $this->resolveAfterAction, reason: $this->actionNote ?: null);
    }

    /**
     * Execute a mod list disable action.
     */
    private function executeDisableModList(Report $report): ?ReportAction
    {
        $modList = $report->reportable;

        if (! $modList instanceof ModList) {
            return null;
        }

        $this->authorize('disable', $modList);

        $service = resolve(ReportActionService::class);

        return $service->takeAction(report: $report, eventType: TrackingEventType::MOD_LIST_DISABLE, trackable: $modList, actionCallback: fn () => $modList->update(['disabled' => true]), resolveReport: $this->resolveAfterAction, reason: $this->actionNote ?: null);
    }

    /**
     * Execute a mod list enable action.
     */
    private function executeEnableModList(Report $report): ?ReportAction
    {
        $modList = $report->reportable;

        if (! $modList instanceof ModList) {
            return null;
        }

        $this->authorize('enable', $modList);

        $service = resolve(ReportActionService::class);

        return $service->takeAction(report: $report, eventType: TrackingEventType::MOD_LIST_ENABLE, trackable: $modList, actionCallback: fn () => $modList->update(['disabled' => false]), resolveReport: $this->resolveAfterAction, reason: $this->actionNote ?: null);
    }

    /**
     * Execute a mod list hard delete action.
     *
     * The list row is permanently removed. The tracking event still references
     * the list's morph type and id (the in-memory model retains its key after
     * deletion); identifying details are captured into the tracking event's
     * additional data before deletion so the audit trail survives the row's
     * removal. After deletion the report's reportable resolves to null, which
     * the report centre already renders as a "content has been deleted" state.
     */
    private function executeDeleteModList(Report $report): ?ReportAction
    {
        $modList = $report->reportable;

        if (! $modList instanceof ModList) {
            return null;
        }

        $this->authorize('delete', $modList);

        $service = resolve(ReportActionService::class);

        return $service->takeAction(
            report: $report,
            eventType: TrackingEventType::MOD_LIST_DELETE,
            trackable: $modList,
            actionCallback: fn () => $modList->delete(),
            resolveReport: $this->resolveAfterAction,
            additionalData: [
                'mod_list_id' => $modList->id,
                'mod_list_title' => $modList->title,
                'mod_list_owner_id' => $modList->owner_id,
            ],
            reason: $this->actionNote ?: null,
        );
    }

    /**
     * Execute a comment soft delete action.
     */
    private function executeDeleteComment(Report $report): ?ReportAction
    {
        $comment = $report->reportable;

        if (! $comment instanceof Comment) {
            return null;
        }

        $this->authorize('softDelete', $comment);

        $service = resolve(ReportActionService::class);

        return $service->takeAction(report: $report, eventType: TrackingEventType::COMMENT_SOFT_DELETE, trackable: $comment, actionCallback: fn () => $comment->update(['deleted_at' => now(), 'deleted_by' => auth()->id(), 'staff_moderated_at' => now()]), resolveReport: $this->resolveAfterAction, reason: $this->actionNote ?: null);
    }

    /**
     * Execute a comment restore action.
     */
    private function executeRestoreComment(Report $report): ?ReportAction
    {
        $comment = $report->reportable;

        if (! $comment instanceof Comment) {
            return null;
        }

        $this->authorize('restore', $comment);

        $service = resolve(ReportActionService::class);

        return $service->takeAction(report: $report, eventType: TrackingEventType::COMMENT_RESTORE, trackable: $comment, actionCallback: fn () => $comment->update(['deleted_at' => null, 'deleted_by' => null, 'staff_moderated_at' => now()]), resolveReport: $this->resolveAfterAction, reason: $this->actionNote ?: null);
    }

    private function closeNoteModal(): void
    {
        $this->showNoteModal = false;
        $this->reset(['noteReportId', 'noteKind', 'noteBody']);
    }

    private function warnClosedMeanwhile(): void
    {
        Flux::toast(text: 'This report was closed in the meantime.', variant: 'warning');
        $this->closeNoteModal();
    }

    /**
     * The authors told about the action in their Moderator chat. Bans keep their own notification instead.
     *
     * @return SupportCollection<int, User>
     */
    private function actionMessageRecipients(Report $report): SupportCollection
    {
        /** @var Model|null $subject */
        $subject = $report->reportable;

        if ($subject === null || in_array($this->selectedAction, ['ban_user', 'unban_user'], true)) {
            return new SupportCollection;
        }

        return resolve(ModeratorChatService::class)->recipientsFor($subject);
    }

    /**
     * Get the user to ban based on the report type.
     */
    private function getUserToBan(Report $report): User
    {
        $reportable = $report->reportable;

        if ($reportable instanceof User) {
            return $reportable;
        }

        // For mods, ban the owner
        if ($reportable instanceof Mod && $reportable->owner !== null) {
            return $reportable->owner;
        }

        // For addons, ban the owner
        if ($reportable instanceof Addon && $reportable->owner !== null) {
            return $reportable->owner;
        }

        // For comments, ban the author
        if ($reportable instanceof Comment) {
            return $reportable->user;
        }

        // For mod lists, ban the owner
        if ($reportable instanceof ModList && $reportable->owner !== null) {
            return $reportable->owner;
        }

        throw new RuntimeException('Cannot determine user to ban from report.');
    }

    /**
     * Get the expiration date based on the selected duration.
     */
    private function getExpirationDate(): CarbonInterface
    {
        return match ($this->banDuration) {
            '1_hour' => now()->addHour(),
            '24_hours' => now()->addDay(),
            '7_days' => now()->addWeek(),
            '30_days' => now()->addMonth(),
            default => now()->addHour(),
        };
    }

    /**
     * Mark any unread notifications for this report as read for the current user.
     */
    private function markReportNotificationsAsRead(Report $report): void
    {
        /** @var User $user */
        $user = auth()->user();

        $user->unreadNotifications()->where('type', ReportSubmittedNotification::class)->get()->filter(fn (DatabaseNotification $notification): bool => ($notification->data['report_id'] ?? null) === $report->id)->each(fn (DatabaseNotification $notification) => $notification->markAsRead());
    }
};
