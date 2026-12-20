<?php

declare(strict_types=1);

use App\Enums\ReportStatus;
use App\Enums\TrackingEventType;
use App\Models\Report;
use App\Models\ReportAction;
use App\Models\ReportNote;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Services\ReportActionService;
use App\Support\DataTransferObjects\ReportLinkResult;
use App\Traits\Livewire\LinksModerationReport;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts::base')] #[Title('Moderation Actions - The Forge')] class extends Component
{
    use LinksModerationReport;
    use WithPagination;

    public ?int $linkingActionId = null;

    public ?int $movingFromReportId = null;

    public string $linkReason = '';

    public bool $showLinkModal = false;

    /** Search term for action content. */
    public string $search = '';

    /** Filter by event type. */
    public string $eventTypeFilter = '';

    /** Filter by moderator ID. */
    public string $moderatorFilter = '';

    /** Filter by date from. */
    public ?string $dateFrom = null;

    /** Filter by date to. */
    public ?string $dateTo = null;

    /** Show only actions linked to reports. */
    public bool $reportLinkedOnly = false;

    /**
     * Initialize the component.
     */
    public function mount(): void
    {
        abort_unless((bool) auth()->user()?->isModOrAdmin(), 403, 'Access denied. Moderator privileges required.');
    }

    /**
     * Get paginated moderation actions.
     *
     * @return LengthAwarePaginator<int, TrackingEvent>
     */
    #[Computed]
    public function actions(): LengthAwarePaginator
    {
        $query = TrackingEvent::query()->moderationLog();

        $this->applyFilters($query);

        return $query->latest()->paginate(25, pageName: 'actions-page');
    }

    /**
     * Get distinct moderators who have taken actions.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function moderators(): Collection
    {
        $moderationEventNames = collect(TrackingEventType::moderationActions())->map(fn (TrackingEventType $type): string => $type->value)->all();

        $moderatorIds = TrackingEvent::query()->whereIn('event_name', $moderationEventNames)->where('is_moderation_action', true)->whereNotNull('visitor_id')->distinct()->pluck('visitor_id');

        return User::query()->whereIn('id', $moderatorIds)->orderBy('name')->get();
    }

    /**
     * Get available moderation event types.
     *
     * @return array<int, TrackingEventType>
     */
    #[Computed]
    public function moderationEventTypes(): array
    {
        return TrackingEventType::moderationActions();
    }

    /**
     * Reset all filters.
     */
    public function resetFilters(): void
    {
        $this->search = '';
        $this->eventTypeFilter = '';
        $this->moderatorFilter = '';
        $this->dateFrom = null;
        $this->dateTo = null;
        $this->reportLinkedOnly = false;
        $this->resetPage(pageName: 'actions-page');
    }

    /**
     * Reset pagination when filters change.
     */
    public function updatedSearch(): void
    {
        $this->resetPage(pageName: 'actions-page');
    }

    public function updatedEventTypeFilter(): void
    {
        $this->resetPage(pageName: 'actions-page');
    }

    public function updatedModeratorFilter(): void
    {
        $this->resetPage(pageName: 'actions-page');
    }

    public function updatedDateFrom(): void
    {
        $this->resetPage(pageName: 'actions-page');
    }

    public function updatedDateTo(): void
    {
        $this->resetPage(pageName: 'actions-page');
    }

    public function updatedReportLinkedOnly(): void
    {
        $this->resetPage(pageName: 'actions-page');
    }

    /**
     * Detach a tracking event from a specific report.
     */
    public function detachFromReport(int $trackingEventId, int $reportId): void
    {
        ReportAction::query()->where('tracking_event_id', $trackingEventId)->where('report_id', $reportId)->delete();

        Flux::toast(heading: 'Action Detached', text: 'The action has been detached from the report.', variant: 'success');
        $this->dispatch('$refresh');
    }

    #[Computed]
    public function linkingAction(): ?TrackingEvent
    {
        if ($this->linkingActionId === null) {
            return null;
        }

        return TrackingEvent::query()->moderationLog()->find($this->linkingActionId);
    }

    public function openLinkModal(int $trackingEventId, ?int $fromReportId = null): void
    {
        TrackingEvent::query()->moderationLog()->findOrFail($trackingEventId);

        $this->linkingActionId = $trackingEventId;
        $this->movingFromReportId = $fromReportId;
        $this->linkReason = '';
        $this->resetModerationReport();
        $this->showLinkModal = true;
    }

    public function saveLink(): void
    {
        abort_if($this->linkingActionId === null, 404);

        $trackingEvent = TrackingEvent::query()->moderationLog()->findOrFail($this->linkingActionId);

        $this->validate(['moderationReportId' => 'required']);

        $report = Report::query()->with('reportable')->find($this->moderationReportId);

        if (! $report instanceof Report) {
            throw ValidationException::withMessages(['moderationReportId' => 'The selected report no longer exists.']);
        }

        $from = null;

        if ($this->movingFromReportId !== null) {
            if ($report->id === $this->movingFromReportId) {
                throw ValidationException::withMessages(['moderationReportId' => sprintf('Pick a report other than Report #%d.', $report->id)]);
            }

            $from = Report::query()->find($this->movingFromReportId);
        }

        Gate::authorize('update', $report);

        if ($from instanceof Report) {
            Gate::authorize('update', $from);
        }

        if ($this->moderationResolveReport && mb_trim($this->linkReason) === '') {
            throw ValidationException::withMessages(['linkReason' => 'A reason is required to resolve the report.']);
        }

        $service = resolve(ReportActionService::class);

        if ($this->movingFromReportId !== null) {
            $noLongerLinked = ValidationException::withMessages(['moderationReportId' => sprintf('This action is no longer linked to Report #%d.', $this->movingFromReportId)]);

            if (! $from instanceof Report) {
                throw $noLongerLinked;
            }

            try {
                $service->moveAction($trackingEvent, $from, $report);
            } catch (ModelNotFoundException) {
                throw $noLongerLinked;
            }
        } elseif (! $service->linkExistingAction($report, $trackingEvent)->wasRecentlyCreated) {
            Flux::toast(text: sprintf(ReportLinkResult::ALREADY_LINKED, $report->id), variant: 'warning');

            return;
        }

        if ($this->moderationResolveReport && ! $service->closeReport($report, ReportStatus::RESOLVED, $this->linkReason) instanceof ReportNote) {
            Flux::toast(text: ReportLinkResult::CLOSED_MEANWHILE, variant: 'warning');
        }

        Flux::toast(text: sprintf($this->movingFromReportId === null ? 'Action linked to Report #%d.' : 'Action moved to Report #%d.', $report->id));

        $this->showLinkModal = false;
        $this->reset('linkingActionId', 'movingFromReportId', 'linkReason');
        $this->resetModerationReport();
    }

    /**
     * Get the active filters for display.
     *
     * @return array<int, string>
     */
    public function getActiveFilters(): array
    {
        $filters = [];

        if ($this->search !== '' && $this->search !== '0') {
            $filters[] = sprintf("Search: '%s'", $this->search);
        }

        if ($this->eventTypeFilter !== '' && $this->eventTypeFilter !== '0') {
            $eventType = TrackingEventType::tryFrom($this->eventTypeFilter);
            if ($eventType) {
                $filters[] = sprintf('Type: %s', $eventType->label());
            }
        }

        if ($this->moderatorFilter !== '' && $this->moderatorFilter !== '0') {
            $moderator = $this->moderators()->firstWhere('id', (int) $this->moderatorFilter);
            if ($moderator) {
                $filters[] = sprintf('Moderator: %s', $moderator->name);
            }
        }

        if ($this->dateFrom && $this->dateTo) {
            $filters[] = sprintf('Date: %s - %s', $this->dateFrom, $this->dateTo);
        } elseif ($this->dateFrom) {
            $filters[] = sprintf('From: %s', $this->dateFrom);
        } elseif ($this->dateTo) {
            $filters[] = sprintf('Until: %s', $this->dateTo);
        }

        if ($this->reportLinkedOnly) {
            $filters[] = 'Linked to reports only';
        }

        return $filters;
    }

    /**
     * Apply filters to the query.
     *
     * @param  Builder<TrackingEvent>  $query
     */
    private function applyFilters(Builder $query): void
    {
        if ($this->search !== '' && $this->search !== '0') {
            // Match the search term anywhere in the serialized event payload; the cast to a plain string differs per
            // database driver.
            $driver = DB::getDriverName();
            $jsonAsText = match ($driver) {
                'mysql' => 'CAST(event_data AS CHAR)',
                'sqlite' => 'CAST(event_data AS TEXT)',
                default => 'event_data::text',
            };

            $query->where(function (Builder $q) use ($jsonAsText): void {
                $q->whereRaw(sprintf('LOWER(%s) LIKE ?', $jsonAsText), ['%'.mb_strtolower($this->search).'%']);
            });
        }

        if ($this->eventTypeFilter !== '' && $this->eventTypeFilter !== '0') {
            $query->where('event_name', $this->eventTypeFilter);
        }

        if ($this->moderatorFilter !== '' && $this->moderatorFilter !== '0') {
            $query->where('visitor_id', (int) $this->moderatorFilter);
        }

        if ($this->dateFrom) {
            $query->where('created_at', '>=', $this->dateFrom.' 00:00:00');
        }

        if ($this->dateTo) {
            $query->where('created_at', '<=', $this->dateTo.' 23:59:59');
        }

        if ($this->reportLinkedOnly) {
            $query->whereHas('reports');
        }
    }
};
