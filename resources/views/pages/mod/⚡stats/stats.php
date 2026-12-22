<?php

declare(strict_types=1);

use App\Models\Mod;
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
    public Mod $mod;

    public function mount(int $modId, string $slug): void
    {
        $this->mod = Mod::query()->withoutGlobalScope(PublishedScope::class)->findOrFail($modId);

        if ($this->mod->slug !== $slug) {
            $this->redirectRoute('mod.stats', ['modId' => $this->mod->id, 'slug' => $this->mod->slug]);
        }

        Gate::authorize('viewStats', $this->mod);
    }

    /**
     * Re-authorize on every subsequent request.
     */
    public function hydrate(): void
    {
        Gate::authorize('viewStats', $this->mod);
    }

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function report(): array
    {
        return resolve(StatsService::class)->forMod($this->mod, $this->range);
    }
};
