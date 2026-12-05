<?php

declare(strict_types=1);

use App\Models\Collaborator;
use App\Models\Mod;
use App\Models\Scopes\PublishedScope;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

new #[Layout('layouts::base')] class extends Component
{
    #[Locked]
    public Mod $mod;

    public function mount(int $modId, string $slug): void
    {
        $this->mod = Mod::query()->withoutGlobalScope(PublishedScope::class)->findOrFail($modId);

        if ($this->mod->slug !== $slug) {
            $this->redirectRoute('mod.collaborators', ['modId' => $this->mod->id, 'slug' => $this->mod->slug]);
        }

        Gate::authorize('viewTeam', [Collaborator::class, $this->mod]);
    }

    /**
     * Re-authorize on every subsequent request.
     */
    public function hydrate(): void
    {
        Gate::authorize('viewTeam', [Collaborator::class, $this->mod]);
    }
};
