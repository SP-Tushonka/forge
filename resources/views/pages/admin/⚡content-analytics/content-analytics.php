<?php

declare(strict_types=1);

use App\Enums\StatsGrain;
use App\Enums\StatsSubject;
use App\Services\SiteStatsService;
use App\Support\DataTransferObjects\SiteStatsFilters;
use App\Support\DataTransferObjects\StatsRange;
use App\Support\Stats\SptLine;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Layout('layouts::base')] #[Title('Content Analytics - The Forge')] class extends Component
{
    #[Url]
    public string $content = 'all';

    #[Url]
    public string $line = 'all';

    #[Url]
    public string $days = '30';

    #[Url]
    public string $grain = 'daily';

    public string $metric = 'downloads';

    public function boot(): void
    {
        abort_unless((bool) auth()->user()?->isAdmin(), 403, 'Access denied. Staff privileges required.');
    }

    public function mount(): void
    {
        // Livewire decodes URL values as JSON, which turns 5.0 into 5 and 3.10 into 3.1.
        $line = request()->query('line');
        $this->line = is_string($line) ? $line : 'all';

        $this->content = $this->filters->kind->value ?? 'all';
        $this->line = $this->filters->line === null ? 'all' : SptLine::slug($this->filters->line);
        $this->updatedDays();
    }

    public function updatedDays(): void
    {
        if (! in_array($this->days, StatsRange::SITE_RANGES, true)) {
            $this->days = (string) StatsRange::DEFAULT_DAYS;
        }

        $grains = StatsRange::siteGrains($this->days);

        if (! in_array(StatsGrain::tryFrom($this->grain), $grains, true)) {
            $this->grain = $grains[0]->value;
        }
    }

    /**
     * @return list<int>
     */
    #[Computed]
    public function lines(): array
    {
        return resolve(SiteStatsService::class)->lines();
    }

    #[Computed]
    public function filters(): SiteStatsFilters
    {
        $kind = StatsSubject::tryFrom($this->content);
        $line = SptLine::parse($this->line);
        $line = in_array($line, $this->lines, true) ? $line : null;

        return new SiteStatsFilters(
            $kind,
            $line,
            StatsRange::forSite($this->days, $this->grain, resolve(SiteStatsService::class)->firstDay($kind, $line)),
        );
    }

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function report(): array
    {
        $report = resolve(SiteStatsService::class)->report($this->filters);

        return [
            ...$report,
            'uploads' => $this->emptyWithoutValues($report['uploads']),
            'total_size' => $this->emptyWithoutValues($report['total_size']),
            'typical_size' => $this->emptyWithoutValues($report['typical_size']),
        ];
    }

    /**
     * The report always labels these charts, and a chart only shows its empty text without labels.
     *
     * @param  array{labels: array<string, string>, rows: list<array<string, int|float|string|null>>}  $series
     * @return array{labels: array<string, string>, rows: list<array<string, int|float|string|null>>}
     */
    private function emptyWithoutValues(array $series): array
    {
        $hasValues = array_any($series['rows'], fn (array $row): bool => array_filter(array_intersect_key($row, $series['labels'])) !== []);

        return $hasValues ? $series : ['labels' => [], 'rows' => []];
    }
};
