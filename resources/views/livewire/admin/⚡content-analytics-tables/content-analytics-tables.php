<?php

declare(strict_types=1);

use App\Enums\StatsSubject;
use App\Services\SiteStatsService;
use App\Services\SiteStatsTablesService;
use App\Support\DataTransferObjects\SiteStatsFilters;
use App\Support\DataTransferObjects\StatsRange;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Lazy;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The categories, countries and top 10 lists of Content Analytics. They take longer to add up than the rest of the page.
 */
new #[Lazy] class extends Component
{
    #[Locked]
    public ?StatsSubject $kind = null;

    #[Locked]
    public ?int $line = null;

    #[Locked]
    public string $days = '30';

    public function boot(): void
    {
        abort_unless((bool) auth()->user()?->isAdmin(), 403, 'Access denied. Staff privileges required.');
    }

    #[Computed]
    public function filters(): SiteStatsFilters
    {
        return new SiteStatsFilters(
            $this->kind,
            $this->line,
            StatsRange::forSite($this->days, null, resolve(SiteStatsService::class)->firstDay($this->kind, $this->line)),
        );
    }

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function tables(): array
    {
        return resolve(SiteStatsTablesService::class)->tables($this->filters);
    }

    public function placeholder(): string
    {
        return <<<'HTML'
        <div>
            <flux:skeleton.group
                animate="shimmer"
                class="grid grid-cols-1 gap-4 lg:grid-cols-2"
            >
                @for ($card = 0; $card < 6; $card++)
                    <div class="space-y-4 rounded-lg bg-gray-900 p-4 shadow-xl">
                        <flux:skeleton class="h-4 w-32 rounded" />
                        @for ($row = 0; $row < 10; $row++)
                            <div class="flex items-center justify-between gap-4">
                                <flux:skeleton class="h-4 w-1/2 rounded" />
                                <flux:skeleton class="h-4 w-16 rounded" />
                            </div>
                        @endfor
                    </div>
                @endfor
            </flux:skeleton.group>
        </div>
        HTML;
    }
};
