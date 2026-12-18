<?php

declare(strict_types=1);

namespace App\Support\DataTransferObjects;

use Carbon\CarbonInterface;

/**
 * What issuing the next warning to a member would do. activeWarnings includes the warning being issued;
 * longerBanEndsAt is set when a ban step is reached but the ban already in force lasts at least as long.
 */
final readonly class WarningOutcome
{
    public function __construct(
        public int $activeWarnings,
        public ?string $banDuration,
        public ?CarbonInterface $banEndsAt,
        public ?CarbonInterface $longerBanEndsAt,
    ) {}

    public function addsBan(): bool
    {
        return $this->banDuration !== null && ! $this->longerBanEndsAt instanceof CarbonInterface;
    }
}
