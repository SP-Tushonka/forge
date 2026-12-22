<?php

declare(strict_types=1);

use App\Enums\TrackingEventType;
use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\Comment;
use App\Models\Mod;
use App\Models\ModList;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\Report;
use App\Models\TrackingEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts::base')] #[Title('Moderation History - The Forge')] class extends Component
{
    use WithPagination;

    /** One of user, mod or addon. */
    #[Locked]
    public string $type;

    #[Locked]
    public int $id;

    /**
     * Content types left out of a user's history: mods, addons, comments or lists.
     *
     * @var array<int, string>
     */
    public array $hidden = [];

    public function mount(string $type, int $id): void
    {
        $this->authorize('viewAny', Report::class);

        $this->type = $type;
        $this->id = $id;

        $this->target();
    }

    #[Computed]
    public function target(): User|Mod|Addon
    {
        return match ($this->type) {
            'user' => User::query()->findOrFail($this->id),
            'mod' => Mod::query()->withoutGlobalScopes()->findOrFail($this->id),
            'addon' => Addon::query()->withoutGlobalScopes()->findOrFail($this->id),
            default => abort(404),
        };
    }

    /**
     * @return LengthAwarePaginator<int, TrackingEvent>
     */
    #[Computed]
    public function actions(): LengthAwarePaginator
    {
        return TrackingEvent::query()
            ->moderationLog()
            ->where(fn (Builder $query) => $this->whereAgainstTarget($query))
            ->latest()
            ->latest('id')
            ->paginate(25, pageName: 'history-page');
    }

    public function updatedHidden(): void
    {
        $this->resetPage(pageName: 'history-page');
    }

    /**
     * @param  Builder<TrackingEvent>  $query
     */
    private function whereAgainstTarget(Builder $query): void
    {
        if ($this->type === 'mod') {
            $this->orWhereContent($query, Mod::class, ModVersion::class, 'mod_id', [$this->id]);

            return;
        }

        if ($this->type === 'addon') {
            $this->orWhereContent($query, Addon::class, AddonVersion::class, 'addon_id', [$this->id]);

            return;
        }

        $memberBans = [
            TrackingEventType::ISSUE_BAN->value,
            TrackingEventType::ISSUE_UNBAN->value,
            TrackingEventType::COMMENTING_BAN->value,
            TrackingEventType::COMMENTING_UNBAN->value,
        ];

        $this->orWhereVisitable($query, User::class, [$this->id]);
        $query->orWhere(fn (Builder $q) => $q
            ->whereIn('event_name', $memberBans)
            ->whereJsonContains('event_data->banned_user_id', $this->id));
        $query->orWhere(fn (Builder $q) => $q
            ->whereIn('event_name', [TrackingEventType::IP_BAN->value, TrackingEventType::IP_UNBAN->value])
            ->whereJsonContains('event_data->user_id', $this->id));

        // Issue and comment bans name the mod or addon but are against the banned user, who is matched above.
        if (! in_array('mods', $this->hidden, true)) {
            $this->orWhereContent($query, Mod::class, ModVersion::class, 'mod_id', $this->ownedOrCoOwned(Mod::class), $memberBans);
        }

        if (! in_array('addons', $this->hidden, true)) {
            $this->orWhereContent($query, Addon::class, AddonVersion::class, 'addon_id', $this->ownedOrCoOwned(Addon::class), $memberBans);
        }

        if (! in_array('comments', $this->hidden, true)) {
            $this->orWhereVisitable($query, Comment::class, Comment::query()->withoutGlobalScopes()->select('id')->where('user_id', $this->id));
        }

        if (! in_array('lists', $this->hidden, true)) {
            $this->orWhereVisitable($query, ModList::class, ModList::query()->withoutGlobalScopes()->select('id')->where('owner_id', $this->id));
        }
    }

    /**
     * Actions on the given mods or addons, and on their versions.
     *
     * @param  Builder<TrackingEvent>  $query
     * @param  class-string<Mod|Addon>  $parent
     * @param  class-string<ModVersion|AddonVersion>  $version
     * @param  Builder<Mod>|Builder<Addon>|array<int, int>  $parentIds
     * @param  array<int, string>  $exceptParentEvents  Event names not counted against the parent itself.
     */
    private function orWhereContent(Builder $query, string $parent, string $version, string $foreignKey, Builder|array $parentIds, array $exceptParentEvents = []): void
    {
        $this->orWhereVisitable($query, $parent, $parentIds, $exceptParentEvents);
        $versionIds = $version::query()->withoutGlobalScopes()->select('id')->whereIn($foreignKey, $parentIds);

        $this->orWhereVisitable($query, $version, $versionIds);

        if ($version === ModVersion::class) {
            $this->orWhereVisitable($query, ModVersionBuild::class, ModVersionBuild::query()->select('id')->whereIn('mod_version_id', $versionIds));
        }
    }

    /**
     * @param  Builder<TrackingEvent>  $query
     * @param  class-string  $type
     * @param  Builder<covariant Model>|array<int, int>  $ids
     * @param  array<int, string>  $exceptEvents
     */
    private function orWhereVisitable(Builder $query, string $type, Builder|array $ids, array $exceptEvents = []): void
    {
        $query->orWhere(fn (Builder $q) => $q
            ->where('visitable_type', $type)
            ->whereIn('visitable_id', $ids)
            ->when($exceptEvents !== [], fn (Builder $q) => $q->whereNotIn('event_name', $exceptEvents)));
    }

    /**
     * IDs of the mods or addons the user owns or co-owns, as a subquery.
     *
     * @param  class-string<Mod|Addon>  $model
     * @return Builder<Mod>|Builder<Addon>
     */
    private function ownedOrCoOwned(string $model): Builder
    {
        $coOwned = DB::table('collaborators')
            ->select('authorable_id')
            ->where('authorable_type', $model)
            ->where('user_id', $this->id);

        return $model::query()
            ->withoutGlobalScopes()
            ->select('id')
            ->where(function (Builder $q) use ($coOwned): void {
                $q->where('owner_id', $this->id)->orWhereIn('id', $coOwned);
            });
    }
};
