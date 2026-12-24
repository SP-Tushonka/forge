<?php

declare(strict_types=1);

use App\Models\Comment;
use App\Models\Mod;
use App\Models\User;
use App\Support\Api\V0\PublicViewpoint;
use App\Support\HomepageSectionCache;
use App\Support\IgnoredContent;
use App\Traits\Livewire\ModeratesMod;
use App\Traits\Livewire\ProvidesReactionSummary;
use App\Traits\Livewire\RendersModSections;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts::base')] class extends Component
{
    use ModeratesMod;
    use ProvidesReactionSummary;
    use RendersModSections;

    /**
     * Render the component.
     *
     * @return array<string, Collection<int, Mod>|Collection<int, Comment>>
     */
    public function with(): array
    {
        $sections = $this->viewDisabled() || IgnoredContent::hasAny(auth()->user())
            ? [
                'featured' => $this->featured(),
                'newest' => $this->newest(),
                'updated' => $this->updated(),
                'recentComments' => $this->recentComments(),
            ]
            : $this->publicSections();

        // One summary covers all three card sections, so the page pays a single query pair rather than three.
        /** @var list<Mod> $cardMods */
        $cardMods = [
            ...($sections['featured'] ?? []),
            ...($sections['newest'] ?? []),
            ...($sections['updated'] ?? []),
        ];

        $this->rememberReactableIds($cardMods);

        return $sections;
    }

    /**
     * The four homepage sections for regular visitors, hydrated from the cached guest-viewpoint id sets.
     *
     * @return array<string, Collection<int, Mod>|Collection<int, Comment>>
     */
    protected function publicSections(): array
    {
        $featuredPool = $this->rememberSectionIds(
            HomepageSectionCache::FEATURED,
            fn (): SupportCollection => $this->featuredQuery(false)->pluck('mods.id'),
        );
        $newestIds = $this->rememberSectionIds(
            HomepageSectionCache::NEWEST,
            fn (): SupportCollection => $this->newestQuery(false)->limit(self::SECTION_ID_BUFFER)->pluck('mods.id'),
        );
        $updatedIds = $this->rememberSectionIds(
            HomepageSectionCache::UPDATED,
            fn (): SupportCollection => $this->updatedQuery(false)->limit(self::SECTION_ID_BUFFER)->pluck('mods.id'),
        );
        $commentIds = $this->rememberSectionIds(
            HomepageSectionCache::COMMENTS,
            fn (): SupportCollection => $this->recentCommentsQuery(null)->limit(self::SECTION_ID_BUFFER)->pluck('comments.id'),
        );

        $featuredIds = array_values(collect($featuredPool)->shuffle()->take(self::SECTION_SIZE)->all());

        $mods = $this->hydrateMods([...$featuredIds, ...$newestIds, ...$updatedIds]);

        return [
            'featured' => $this->pickMods($mods, $featuredIds),
            'newest' => $this->pickMods($mods, $newestIds),
            'updated' => $this->pickMods($mods, $updatedIds),
            'recentComments' => $this->hydrateComments($commentIds),
        ];
    }

    /**
     * Read a section's cached id list, computing it from the given query under the public viewpoint on a miss.
     *
     * @param  callable(): SupportCollection<array-key, mixed>  $query
     * @return list<int>
     */
    protected function rememberSectionIds(string $section, callable $query): array
    {
        return HomepageSectionCache::remember(
            $section,
            fn (): array => PublicViewpoint::run(fn (): array => $this->toIdList($query())),
        );
    }

    /**
     * Load the given comments with the relationships the activity feed renders, re-applying the visibility rules.
     *
     * @param  list<int>  $ids
     * @return Collection<int, Comment>
     */
    protected function hydrateComments(array $ids): Collection
    {
        if ($ids === []) {
            return new Collection();
        }

        return $this->recentCommentsQuery(null)
            ->whereIn('comments.id', $ids)
            ->limit(self::SECTION_SIZE)
            ->get();
    }

    /**
     * Featured mods for the homepage listing.
     *
     * @return Collection<int, Mod>
     */
    protected function featured(): Collection
    {
        return $this->featuredQuery($this->viewDisabled())
            ->withoutIgnoredBy(auth()->user())
            ->with(['latestVersion', 'latestVersion.latestSptVersion', 'owner:id,name', 'collaborators:id,name', 'license:id,name,link'])
            ->withVisibilityFlags()
            ->inRandomOrder()
            ->limit(self::SECTION_SIZE)
            ->get();
    }

    /**
     * Base query for featured mods visible on the homepage.
     *
     * @return Builder<Mod>
     */
    protected function featuredQuery(bool $viewDisabled): Builder
    {
        return Mod::query()
            ->whereFeatured(true)
            ->whereHas('versions', function (Builder $query) use ($viewDisabled): void {
                $query->where('disabled', false);
                if (! $viewDisabled) {
                    $query->whereNotNull('published_at');
                }
            })
            ->unless($viewDisabled, fn (Builder $q): Builder => $q->where('mods.disabled', false));
    }

    /**
     * Newest mods for the homepage listing.
     *
     * @return Collection<int, Mod>
     */
    protected function newest(): Collection
    {
        return $this->newestQuery($this->viewDisabled())
            ->withoutIgnoredBy(auth()->user())
            ->with(['latestVersion', 'latestVersion.latestSptVersion', 'owner:id,name', 'collaborators:id,name', 'license:id,name,link'])
            ->withVisibilityFlags()
            ->limit(self::SECTION_SIZE)
            ->get();
    }

    /**
     * Base query for the newest mods visible on the homepage, ordered by creation date.
     *
     * @return Builder<Mod>
     */
    protected function newestQuery(bool $viewDisabled): Builder
    {
        return Mod::query()
            ->whereHas('versions', function (Builder $query) use ($viewDisabled): void {
                $query->where('disabled', false);
                if (! $viewDisabled) {
                    $query->whereNotNull('published_at');
                }
            })
            ->unless($viewDisabled, fn (Builder $q): Builder => $q->where('mods.disabled', false))
            ->latest();
    }

    /**
     * Latest updated mods for the homepage listing.
     *
     * @return Collection<int, Mod>
     */
    protected function updated(): Collection
    {
        return $this->updatedQuery($this->viewDisabled())
            ->withoutIgnoredBy(auth()->user())
            ->with(['latestUpdatedVersion', 'latestUpdatedVersion.latestSptVersion', 'owner:id,name', 'collaborators:id,name', 'license:id,name,link'])
            ->withVisibilityFlags()
            ->limit(self::SECTION_SIZE)
            ->get();
    }

    /**
     * Base query for the most recently updated mods visible on the homepage, ordered by their versions' latest build
     * date.
     *
     * @return Builder<Mod>
     */
    protected function updatedQuery(bool $viewDisabled): Builder
    {
        return Mod::query()
            ->select('mods.*')
            ->join('mod_versions as latest_version', function (JoinClause $join) use ($viewDisabled): void {
                $join
                    ->on('latest_version.mod_id', '=', 'mods.id')
                    ->whereNotNull('latest_version.published_at')
                    ->where('latest_version.disabled', false)
                    ->whereExists(function (Illuminate\Database\Query\Builder $query) use ($viewDisabled): void {
                        $query->select(DB::raw(1))->from('mod_version_spt_version')->join('spt_versions', 'mod_version_spt_version.spt_version_id', '=', 'spt_versions.id')->whereColumn('mod_version_spt_version.mod_version_id', 'latest_version.id')->unless($viewDisabled, fn (Illuminate\Database\Query\Builder $q) => $q->where('spt_versions.version', '!=', '0.0.0')->whereNotNull('spt_versions.publish_date')->where('spt_versions.publish_date', '<=', now()));
                    })
                    ->where('latest_version.latest_build_at', '=', function (Illuminate\Database\Query\Builder $query): void {
                        $query->select(DB::raw('MAX(mv2.latest_build_at)'))->from('mod_versions as mv2')->whereColumn('mv2.mod_id', 'mods.id')->whereNotNull('mv2.published_at')->where('mv2.disabled', false)->whereNull('mv2.held_at');
                    });
            })
            ->unless($viewDisabled, fn (Builder $q): Builder => $q->where('mods.disabled', false))
            ->latest('latest_version.latest_build_at');
    }

    /**
     * Recent comments on mods for the homepage activity feed.
     *
     * @return Collection<int, Comment>
     */
    protected function recentComments(): Collection
    {
        return $this->recentCommentsQuery(auth()->user())
            ->limit(self::SECTION_SIZE)
            ->get();
    }

    /**
     * Base query for recent clean comments on publicly visible mods, newest first.
     *
     * @return Builder<Comment>
     */
    protected function recentCommentsQuery(?User $user): Builder
    {
        return Comment::query()
            ->clean()
            ->visibleToUser($user)
            ->shownToPublic()
            ->whereHasMorph('commentable', [Mod::class], function (Builder $query) use ($user): void {
                $query->withoutGlobalScopes()
                    ->where('disabled', false)
                    ->whereNotNull('published_at')
                    ->where('published_at', '<=', now())
                    ->whereNotIn('mods.id', IgnoredContent::hiddenModIds($user));
            })
            ->with([
                'user:id,name,user_role_id,profile_photo_path',
                'user.role:id,name,color_class,icon',
                'commentable',
            ])
            ->latest();
    }
};
