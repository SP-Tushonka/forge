<?php

declare(strict_types=1);

namespace App\Traits\Livewire;

use App\Support\DataTransferObjects\StatsRange;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

/**
 * The range and grouping controls of a stats page, bound by x-stats.controls.
 */
trait HasStatsRange
{
    #[Url]
    public string $days = '30';

    #[Url]
    public string $grain = 'daily';

    public function updatedDays(): void
    {
        if ($this->days === '7') {
            $this->grain = 'daily';
        }
    }

    #[Computed]
    public function range(): StatsRange
    {
        return StatsRange::make($this->days, $this->grain);
    }
}
