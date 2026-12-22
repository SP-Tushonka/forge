<?php

declare(strict_types=1);

namespace App\Traits\Livewire;

use App\Services\ReportActionService;
use App\Support\DataTransferObjects\ReportLinkResult;
use Flux\Flux;
use Illuminate\Validation\ValidationException;

trait LinksModerationReport
{
    public ?int $moderationReportId = null;

    public bool $moderationResolveReport = false;

    protected function withModerationReport(string $closingNote, callable $action, string $reasonField = 'moderationReason'): ?ReportLinkResult
    {
        if ($this->moderationReportId !== null && $this->moderationResolveReport && mb_trim($closingNote) === '') {
            throw ValidationException::withMessages([$reasonField => 'A reason is required to resolve the report.']);
        }

        $result = resolve(ReportActionService::class)->linkWhile(
            $this->moderationReportId,
            $this->moderationResolveReport,
            $closingNote,
            $action,
        );

        $warning = $result?->warning();

        if ($warning !== null) {
            Flux::toast(text: $warning, variant: 'warning');
        }

        return $result;
    }

    protected function resetModerationReport(): void
    {
        $this->reset('moderationReportId', 'moderationResolveReport');
    }
}
