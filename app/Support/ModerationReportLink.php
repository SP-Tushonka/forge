<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Report;
use Illuminate\Container\Attributes\Scoped;

/**
 * The report the moderation action in progress answers, and how many tracking events were linked to it so far.
 */
#[Scoped]
final class ModerationReportLink
{
    public ?Report $report = null;

    public int $linked = 0;

    public function begin(Report $report): void
    {
        $this->report = $report;
        $this->linked = 0;
    }

    public function end(): int
    {
        $linked = $this->linked;

        $this->report = null;
        $this->linked = 0;

        return $linked;
    }
}
