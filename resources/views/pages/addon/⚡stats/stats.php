<?php

declare(strict_types=1);

use App\Models\Addon;
use App\Models\Scopes\PublishedScope;
use App\Services\StatsService;
use App\Traits\Livewire\HasStatsRange;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

new #[Layout('layouts::base')] class extends Component
{
    use HasStatsRange;

    #[Locked]
    public Addon $addon;

    public function mount(int $addonId, string $slug): void
    {
        $this->addon = Addon::query()->withoutGlobalScope(PublishedScope::class)->findOrFail($addonId);

        if ($this->addon->slug !== $slug) {
            $this->redirectRoute('addon.stats', ['addonId' => $this->addon->id, 'slug' => $this->addon->slug]);
        }

        Gate::authorize('viewStats', $this->addon);
    }

    /**
     * Re-authorize on every subsequent request.
     */
    public function hydrate(): void
    {
        Gate::authorize('viewStats', $this->addon);
    }

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function report(): array
    {
        return resolve(StatsService::class)->forAddon($this->addon, $this->range);
    }
};
