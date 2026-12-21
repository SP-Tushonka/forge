<?php

declare(strict_types=1);

namespace App\View\Components\Moderation;

use App\Models\Report;
use App\Services\ReportActionService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\Component;
use Illuminate\View\View;

final class ReportPicker extends Component
{
    public function __construct(public ?Model $target = null, public ?int $selected = null, public ?int $exclude = null) {}

    public function shouldRender(): bool
    {
        return Gate::allows('viewAny', Report::class);
    }

    /**
     * @return Collection<int, Report>
     */
    public function reports(): Collection
    {
        $reports = resolve(ReportActionService::class)->pendingReportsFor($this->target);

        if ($this->selected !== null && $reports->doesntContain('id', $this->selected)) {
            $selected = Report::query()->find($this->selected);

            if ($selected !== null) {
                $reports = $reports->prepend($selected);
            }
        }

        return $reports->reject(fn (Report $report): bool => $report->id === $this->exclude)->values();
    }

    public function render(): View
    {
        return view('components.moderation.report-picker');
    }
}
