<?php

declare(strict_types=1);

use App\Enums\PublishingBlockKind;
use App\Enums\StatsSubject;
use App\Models\User;
use App\Services\StatsService;
use App\Traits\Livewire\HasStatsRange;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Layout('layouts::base')] class extends Component
{
    use HasStatsRange;

    /**
     * @var list<string>
     */
    private const array SORTABLE = ['name', 'downloads', 'views'];

    #[Url]
    public string $tab = 'mods';

    #[Url]
    public string $sortBy = 'downloads';

    #[Url]
    public string $sortDirection = 'desc';

    /**
     * Put the switch on the tab that is shown when the URL asks for one the user doesn't have.
     */
    public function mount(): void
    {
        $this->tab = $this->subject === StatsSubject::Addon ? 'addons' : 'mods';
    }

    public function sort(string $column): void
    {
        if (! in_array($column, self::SORTABLE, true)) {
            return;
        }

        $this->sortDirection = $this->sortBy === $column && $this->sortDirection === 'desc' ? 'asc' : 'desc';
        $this->sortBy = $column;
    }

    /**
     * @return list<PublishingBlockKind>
     */
    #[Computed]
    public function blockedKinds(): array
    {
        return array_values(array_filter(PublishingBlockKind::cases(), $this->user()->isBlockedFromPublishing(...)));
    }

    /**
     * What the user has stats for.
     *
     * @return list<StatsSubject>
     */
    #[Computed]
    public function subjects(): array
    {
        return array_values(array_filter(
            StatsSubject::cases(),
            fn (StatsSubject $subject): bool => resolve(StatsService::class)->accessibleIds($subject, $this->user()) !== [],
        ));
    }

    /**
     * What the open tab is about, or null when the user has neither mods nor addons.
     */
    #[Computed]
    public function subject(): ?StatsSubject
    {
        $wanted = $this->tab === 'addons' ? StatsSubject::Addon : StatsSubject::Mod;

        return in_array($wanted, $this->subjects, true) ? $wanted : ($this->subjects[0] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function report(): array
    {
        return resolve(StatsService::class)->overview($this->subject ?? StatsSubject::Mod, $this->user(), $this->range);
    }

    /**
     * The overview rows in the chosen order.
     *
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function rows(): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->report['items'];
        $column = in_array($this->sortBy, self::SORTABLE, true) ? $this->sortBy : 'downloads';
        $ascending = $this->sortDirection === 'asc';

        usort($rows, fn (array $a, array $b): int => $ascending ? $a[$column] <=> $b[$column] : $b[$column] <=> $a[$column]);

        return $rows;
    }

    private function user(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
};
