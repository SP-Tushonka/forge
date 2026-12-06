<?php

declare(strict_types=1);

use App\Models\Addon;
use App\Models\Collaborator;
use App\Models\Scopes\PublishedScope;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

new #[Layout('layouts::base')] class extends Component
{
    #[Locked]
    public Addon $addon;

    public function mount(int $addonId, string $slug): void
    {
        $this->addon = Addon::query()->withoutGlobalScope(PublishedScope::class)->findOrFail($addonId);

        if ($this->addon->slug !== $slug) {
            $this->redirectRoute('addon.collaborators', ['addonId' => $this->addon->id, 'slug' => $this->addon->slug]);
        }

        Gate::authorize('viewTeam', [Collaborator::class, $this->addon]);
    }

    /**
     * Re-authorize on every subsequent request.
     */
    public function hydrate(): void
    {
        Gate::authorize('viewTeam', [Collaborator::class, $this->addon]);
    }
};
