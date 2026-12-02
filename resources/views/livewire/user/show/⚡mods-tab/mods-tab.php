<?php

declare(strict_types=1);

use App\Enums\ModSortOrder;
use App\Models\Mod;
use App\Models\User;
use App\Traits\Livewire\ModeratesMod;
use App\Traits\Livewire\ProvidesReactionSummary;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Lazy;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Lazy] class extends Component
{
    use ModeratesMod;
    use ProvidesReactionSummary;
    use WithPagination;

    /**
     * The user ID whose mods are being shown.
     */
    public int $userId;

    /**
     * The sort order value.
     */
    #[Url(as: 'modSort', except: 'created')]
    public string $order = 'created';

    /**
     * Mount the component.
     */
    public function mount(int $userId): void
    {
        $this->userId = $userId;

        if (ModSortOrder::tryFrom($this->order) === null) {
            $this->order = 'created';
        }
    }

    /**
     * Return to the first page when the sort changes.
     */
    public function updatedOrder(): void
    {
        if (ModSortOrder::tryFrom($this->order) === null) {
            $this->order = 'created';
        }

        $this->resetPage();
    }

    /**
     * Get the user.
     */
    #[Computed]
    public function user(): User
    {
        return User::query()->findOrFail($this->userId);
    }

    /**
     * Get the mods for the user.
     *
     * @return LengthAwarePaginator<int, Mod>
     */
    #[Computed]
    public function mods(): LengthAwarePaginator
    {
        $viewer = auth()->user();
        $viewerCanSeeWarnings = $viewer !== null && ($viewer->isModOrAdmin() || $viewer->id === $this->userId);

        $query = $this->user->visibleModsFor($viewer)
            ->with(['owner:id,name', 'additionalAuthors:id,name', 'latestVersion', 'latestVersion.latestSptVersion'])
            ->when($viewerCanSeeWarnings, fn (Builder $query): Builder => $query->withVisibilityFlags())
            ->sortedBy(ModSortOrder::tryFrom($this->order) ?? ModSortOrder::Created);

        // Total using mods.id so the LEFT JOIN against additional_authors doesn't inflate the paginator total.
        $total = $query->toBase()->getCountForPagination(['mods.id']);

        $paginator = $query->paginate(perPage: 10, total: $total);
        $paginator->fragment('mods');

        return $paginator;
    }

    /**
     * @return list<int>
     */
    protected function reactableIds(): array
    {
        $ids = [];

        foreach ($this->mods->items() as $mod) {
            $ids[] = $mod->id;
        }

        return $ids;
    }
};
