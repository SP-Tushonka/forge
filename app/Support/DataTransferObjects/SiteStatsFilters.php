<?php

declare(strict_types=1);

namespace App\Support\DataTransferObjects;

use App\Enums\StatsSubject;

/**
 * The filters of the site-wide stats page.
 */
final readonly class SiteStatsFilters
{
    /**
     * @param  StatsSubject|null  $kind  Null is both mods and addons.
     * @param  int|null  $line  SPT line. Null is all lines, 0 is Legacy.
     */
    public function __construct(
        public ?StatsSubject $kind,
        public ?int $line,
        public StatsRange $range,
    ) {}

    /**
     * @return list<StatsSubject>
     */
    public function kinds(): array
    {
        return $this->kind instanceof StatsSubject ? [$this->kind] : StatsSubject::cases();
    }

    public function includesLine(int $line): bool
    {
        return $this->line === null || $this->line === $line;
    }

    public function cacheKey(): string
    {
        return sprintf('%s:%s:%s', $this->kind->value ?? 'all', $this->line ?? 'all', $this->range->cacheKey());
    }
}
