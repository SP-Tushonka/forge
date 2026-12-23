<?php

declare(strict_types=1);

use App\Enums\EmojiSurface;
use App\Enums\ListPopularityTier;
use App\Enums\TrackingEventType;
use App\Facades\Track;
use App\Models\Mod;
use App\Models\ModIssue;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Services\License\CustomLicenseVerificationService;
use App\Support\IgnoredContent;
use App\Support\LastDownloads;
use App\Support\Stats\DownstreamModsQuery;
use App\Traits\Livewire\HandlesIgnoredContent;
use App\Traits\Livewire\HandlesReactions;
use App\Traits\Livewire\ModeratesAddon;
use App\Traits\Livewire\ModeratesMod;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

new #[Layout('layouts::base')] class extends Component
{
    use HandlesIgnoredContent;
    use HandlesReactions;
    use ModeratesAddon;
    use ModeratesMod;

    /**
     * The mod being shown.
     */
    #[Locked]
    public Mod $mod;

    /**
     * The Open Graph image for social media sharing.
     */
    public ?string $openGraphImage = null;

    /**
     * Mount the component.
     */
    public function mount(int $modId, string $slug): void
    {
        $this->mod = $this->getMod($modId);

        $this->enforceCanonicalSlug($this->mod, $slug);

        Gate::authorize('view', $this->mod);

        $this->openGraphImage = $this->mod->thumbnail;
    }

    /**
     * Re-authorize on every subsequent request. Makes sure the user
     * can actually be allowed to see this.
     */
    public function hydrate(): void
    {
        Gate::authorize('view', $this->mod);
    }

    /**
     * The endorse button owns the write and lives in a child component, so the total in the stats row would
     * otherwise sit stale until the next page load. The counter is written raw, without model events, so nothing
     * else on the page needs re-reading.
     */
    #[On('endorsement-changed')]
    public function refreshEndorsementCount(string $kind, int $id): void
    {
        if ($kind !== 'mod' || $id !== $this->mod->id) {
            $this->skipRender();

            return;
        }

        $fresh = Mod::query()->select(['id', 'endorsements_count'])->whereKey($this->mod->id)->first();

        if ($fresh instanceof Mod) {
            $this->mod->endorsements_count = $fresh->endorsements_count;
        }
    }

    /**
     * Check if the current user should see warnings about this mod.
     */
    public function shouldShowWarnings(): bool
    {
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        // Only show warnings to privileged users (the owner, collaborators, mods, admins)
        if ($user->isModOrAdmin()) {
            return true;
        }

        return $this->mod->isCollaborator($user);
    }

    /**
     * Get the warning messages for this mod.
     *
     * @return array<string, string>
     */
    public function getWarningMessages(): array
    {
        $warnings = [];

        // Single query for all version counts instead of 3 separate count queries
        $versionCounts = $this->mod->versions()
            ->reorder()
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(CASE WHEN published_at IS NOT NULL THEN 1 ELSE 0 END) as published')
            ->selectRaw('SUM(CASE WHEN disabled = false THEN 1 ELSE 0 END) as enabled')
            ->first();

        $total = (int) ($versionCounts->total ?? 0); // @phpstan-ignore cast.int
        $published = (int) ($versionCounts->published ?? 0); // @phpstan-ignore cast.int
        $enabled = (int) ($versionCounts->enabled ?? 0); // @phpstan-ignore cast.int

        if ($total === 0) {
            $warnings['no_versions'] = 'This mod has no versions. Users will be unable to view this mod until a version is created.';
        } else {
            if ($published === 0) {
                $warnings['no_published_versions'] = 'This mod has no published versions. Users will be unable to view this mod until a version is published.';
            }

            if ($enabled === 0) {
                $warnings['no_enabled_versions'] = 'This mod has no enabled versions. Users will be unable to view this mod until a version is enabled.';
            }

            if (! $this->hasPublicVersions()) {
                $user = auth()->user();
                $isPrivilegedUser = $user && ($this->mod->isCollaborator($user) || $user->isModOrAdmin());

                if ($isPrivilegedUser) {
                    $warnings['no_valid_spt_versions'] = 'This mod has no valid published SPT versions. Users will be unable to view this mod until a version with valid SPT compatibility is published and enabled.';
                }
            }
        }

        if (! $this->mod->published_at && $this->mod->publishingRefused()) {
            $warnings['unpublished'] = $this->mod->publishingRefusedMessage();
        } elseif ($this->mod->awaitingLicenseRecheck()) {
            $warnings['license_unpublished'] = 'This mod was unpublished because its LICENSE.md could not be verified. Make sure every linked repository has a non-empty LICENSE.md at its root on the main or master branch, then press Verify license & republish.';
        } elseif (! $this->mod->published_at) {
            $warnings['unpublished'] = 'This mod is unpublished. Users will be unable to view this mod until it is published.';
        }

        if ($this->mod->disabled) {
            $warnings['disabled'] = 'This mod is disabled. Users will be unable to view this mod until it is enabled.';
        }

        return $warnings;
    }

    /**
     * The owner's way back after the nightly audit unpublished their mod: the same throttled check as the forms.
     */
    public function verifyLicenseAndRepublish(CustomLicenseVerificationService $customLicense): void
    {
        if (! $this->mod->awaitingLicenseRecheck()) {
            return;
        }

        $this->authorize('publish', $this->mod);

        $user = auth()->user();

        if ($user === null || ! $customLicense->permitsPublishing($this->mod, $user)) {
            Flux::toast(heading: 'License not verified', text: CustomLicenseVerificationService::FAILURE_MESSAGE, variant: 'danger');

            return;
        }

        $this->mod->published_at = now();
        $this->mod->save();

        Track::eventSync(TrackingEventType::MOD_PUBLISH, $this->mod);

        Flux::toast(heading: 'Mod Published', text: 'Your license was verified and the mod is published again.', variant: 'success');

        $this->dispatch('mod-updated.'.$this->mod->id, published: true);
    }

    /**
     * Get the total version count visible to the current user.
     */
    public function getVersionCount(): int
    {
        $canViewAny =
            auth()
                ->user()
                ?->can('viewAny', [ModVersion::class, $this->mod]) ?? false;

        if ($canViewAny) {
            return $this->mod->versions()->count();
        }

        // Count both modern and legacy publicly visible versions
        $modernCount = $this->mod->versions()->publiclyVisible()->count();
        $legacyCount = $this->mod->versions()->legacyPubliclyVisible()->count();

        return $modernCount + $legacyCount;
    }

    /**
     * Get the total comment count visible to the current user.
     */
    public function getCommentCount(): int
    {
        $user = auth()->user();

        return $this->mod->comments()->visibleToUser($user, $this->mod->seesDeletedComments($user))->count();
    }

    /**
     * Get the total addon count visible to the current user. Matches the addons tab: a mod shown anyway keeps all its
     * addons, since each one would otherwise inherit the mod's hidden state.
     */
    public function getAddonCount(): int
    {
        $user = auth()->user();

        return $this->mod
            ->addons()
            ->when(! $user?->isModOrAdmin(), function (Builder $query): void {
                $query->where('disabled', false)->whereNotNull('published_at')->where('published_at', '<=', now());
            })
            ->unless(IgnoredContent::isHidden($this->mod, $user), fn (Builder $query): Builder => $query->withoutIgnoredBy($user))
            ->whereNull('detached_at')
            ->count();
    }

    /**
     * Get the number of open issues, which is what the tab label counts.
     */
    public function getIssueCount(): int
    {
        return $this->mod->issues()->open()->count();
    }

    /**
     * Get the number of published mods whose latest version depends on this one. Cached like the list-presence counts,
     * since a dependent appearing a few minutes late in the tab label is harmless. Cast because the Redis store keeps
     * numbers unserialized and hands them back as strings.
     */
    public function getDependentCount(): int
    {
        return (int) Cache::remember(
            sprintf('mod:%d:dependent-count', $this->mod->id),
            now()->addMinutes(15),
            fn (): int => count(resolve(DownstreamModsQuery::class)->dependentModIds($this->mod)),
        );
    }

    /**
     * Check if the mod should display a profile binding notice.
     */
    public function requiresProfileBindingNotice(): bool
    {
        // If the notice is explicitly disabled, don't show it
        if ($this->mod->profile_binding_notice_disabled) {
            return false;
        }

        // Otherwise, check if the category shows profile binding notice
        return $this->mod->category && $this->mod->category->shows_profile_binding_notice;
    }

    /**
     * Check if the mod should display the cheat notice.
     */
    public function requiresCheatNotice(): bool
    {
        return $this->mod->cheat_notice;
    }

    /**
     * Mods without an approved Discord thread skip the panel and its lazy request.
     */
    #[Computed]
    public function hasDiscordThread(): bool
    {
        return $this->mod->approvedDiscordThread()->exists();
    }

    /**
     * Get the display version - prefers modern version but falls back to legacy.
     */
    public function getDisplayVersion(): ?ModVersion
    {
        if ($this->mod->latestVersion) {
            return $this->mod->latestVersion;
        }

        return $this->mod->latestLegacyVersion;
    }

    /**
     * The display version's builds a player can download, newest SPT first.
     *
     * @return Collection<int, ModVersionBuild>
     */
    public function displayBuilds(): Collection
    {
        $version = $this->getDisplayVersion();

        if (! $version instanceof ModVersion) {
            return new Collection;
        }

        return ModVersionBuild::newestSptFirst($version->builds->filter(fn (ModVersionBuild $build): bool => $build->isVisible())->toBase());
    }

    /**
     * Get view data.
     *
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $displayVersion = $this->getDisplayVersion();
        $lastDownload = LastDownloads::forMod($this->mod->id);
        $warningMessages = $this->getWarningMessages();

        return [
            'mod' => $this->mod,
            'displayVersion' => $displayVersion,
            'displayBuilds' => $this->displayBuilds(),
            'lastDownload' => $lastDownload,
            'updateAvailable' => LastDownloads::updateAvailable($lastDownload, $displayVersion),
            'shouldShowWarnings' => $this->shouldShowWarnings(),
            'warningMessages' => $warningMessages,
            'canRecheckLicense' => $this->mod->awaitingLicenseRecheck() && Gate::allows('publish', $this->mod),
            'canCreateVersion' => isset($warningMessages['no_versions']) && Gate::allows('create', [ModVersion::class, $this->mod]),
            'requiresProfileBindingNotice' => $this->requiresProfileBindingNotice(),
            'requiresCheatNotice' => $this->requiresCheatNotice(),
            'versionCount' => $this->getVersionCount(),
            'commentCount' => $this->getCommentCount(),
            'addonCount' => $this->getAddonCount(),
            'issueCount' => $this->getIssueCount(),
            'dependentCount' => $this->getDependentCount(),
            'showIssuesTab' => Gate::allows('viewAny', [ModIssue::class, $this->mod]),
            'fikaStatus' => $this->mod->getOverallFikaCompatibility(),
            'presenceSummary' => $this->getPresenceSummary(),
        ];
    }

    protected function ignorableSubject(): Mod
    {
        return $this->mod;
    }

    protected function ignorableUrl(): string
    {
        return $this->mod->detail_url;
    }

    /**
     * Reacting to the mod itself. Distinct from the summarized figure on mod cards, which staff restrict separately.
     */
    protected function reactionSurface(): EmojiSurface
    {
        return EmojiSurface::ModReactions;
    }

    /**
     * Only the one mod on this page carries a bar.
     *
     * @return list<int>
     */
    protected function reactableIds(): array
    {
        return [$this->mod->id];
    }

    /**
     * Build the list-presence blurb shown at the bottom of the mod detail sidebar.
     *
     * The wording adapts to which count is non-zero, and a tiered remark, chosen at random on every render, is appended
     * based on the combined total of lists and favourites. Returns null when the mod is in no lists and has no
     * favourites, so the sidebar can omit the container entirely rather than render an empty-state line.
     *
     * @return array{sentence: string, flavour: string}|null
     */
    protected function getPresenceSummary(): ?array
    {
        ['lists' => $lists, 'favourites' => $favourites] = $this->getListPresenceCounts();

        if ($lists === 0 && $favourites === 0) {
            return null;
        }

        return [
            'sentence' => $this->buildPresenceSentence($lists, $favourites),
            'flavour' => ListPopularityTier::fromTotal($lists + $favourites)->randomSaying(),
        ];
    }

    /**
     * Get the count of non-favourite lists and favourites the mod actively appears in.
     *
     * Lists of every visibility count toward the list total, excluding only the per-user Favourites lists, which are
     * counted separately, and moderator-disabled lists. Tombstoned items are ignored via the active scope. The counts
     * feed a light-hearted blurb that tolerates mild staleness, so they are cached for fifteen minutes rather than
     * recomputed on every request; only the two integers are cached, while the sentence and remark rebuild per render.
     *
     * @return array{lists: int, favourites: int}
     */
    protected function getListPresenceCounts(): array
    {
        return Cache::remember(
            sprintf('mod:%d:list-presence-counts', $this->mod->id),
            now()->addMinutes(15),
            fn (): array => [
                'lists' => $this->mod->listItems()
                    ->active()
                    ->whereHas('modList', fn (Builder $query): Builder => $query
                        ->where('is_default', false)
                        ->where('disabled', false))
                    ->count(),
                'favourites' => $this->mod->listItems()
                    ->active()
                    ->whereHas('modList', fn (Builder $query): Builder => $query
                        ->where('is_default', true)
                        ->where('disabled', false))
                    ->count(),
            ],
        );
    }

    /**
     * Compose the count-driven sentence, pluralizing each clause and dropping any clause whose count is zero. At least
     * one of the two counts is always non-zero here; the empty case is handled earlier by omitting the container.
     */
    protected function buildPresenceSentence(int $lists, int $favourites): string
    {
        if ($favourites === 0) {
            return __('This mod is featured in :lists.', [
                'lists' => trans_choice(':count list|:count lists', $lists, ['count' => $lists]),
            ]);
        }

        if ($lists === 0) {
            return __('This mod has been favourited :favourites.', [
                'favourites' => trans_choice(':count time|:count times', $favourites, ['count' => $favourites]),
            ]);
        }

        return __('This mod is featured in :lists and favourited :favourites.', [
            'lists' => trans_choice(':count list|:count lists', $lists, ['count' => $lists]),
            'favourites' => trans_choice(':count time|:count times', $favourites, ['count' => $favourites]),
        ]);
    }

    /**
     * Get the mod by ID.
     */
    protected function getMod(int $modId): Mod
    {
        $builds = fn (Relation $relation): Relation => $relation instanceof HasMany
            ? $relation->chaperone('modVersion')->with(['latestSptVersion', 'visibleSptVersions', 'virusTotalLinks'])
            : $relation;

        return Mod::with(['sourceCodeLinks', 'category', 'owner', 'collaborators', 'memberships.grants', 'license', 'latestVersion.latestSptVersion', 'latestVersion.latestDependenciesResolved.mod:id,name,slug,thumbnail,thumbnail_hash,owner_id', 'latestVersion.latestDependenciesResolved.mod.owner.role', 'latestVersion.builds' => $builds, 'latestLegacyVersion.builds' => $builds])
            ->findOrFail($modId);
    }

    /**
     * Redirect to the canonical slug route if the given slug is incorrect.
     */
    protected function enforceCanonicalSlug(Mod $mod, string $slug): void
    {
        if ($mod->slug !== $slug) {
            $this->redirectRoute('mod.show', [
                'modId' => $mod->id,
                'slug' => $mod->slug,
            ]);
        }
    }

    /**
     * Check if a mod has versions which are publicly visible versions. This determines if the mod should show warnings
     * to privileged users about regular user visibility.
     */
    private function hasPublicVersions(): bool
    {
        // Check for modern versions with SPT compatibility
        $hasModernVersion = $this->mod->versions()->publiclyVisible()->exists();

        if ($hasModernVersion) {
            return true;
        }

        // Check for legacy versions (no SPT constraint)
        return $this->mod->versions()->legacyPubliclyVisible()->exists();
    }
};
