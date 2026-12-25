<?php

declare(strict_types=1);

namespace App\Support\Stats;

use App\Enums\StatsSubject;
use Carbon\CarbonImmutable;

/**
 * Refreshes the site totals of one UTC day.
 */
final readonly class SiteStatsSync
{
    public function __construct(
        private SiteStatsCollector $collector,
        private SiteStatsWriter $writer,
    ) {}

    /**
     * True when anything was stored.
     */
    public function day(CarbonImmutable $day, StatsSubject ...$kinds): bool
    {
        $lines = SptLineMap::load();
        $changed = false;

        foreach ($kinds as $kind) {
            $changed = $this->writer->write($kind, $day, $this->collector->forDay($kind, $day, $lines)) || $changed;
        }

        return $changed;
    }
}
