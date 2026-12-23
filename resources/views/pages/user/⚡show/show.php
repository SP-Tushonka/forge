<?php

declare(strict_types=1);

use App\Models\Ban;
use App\Models\PublishingBlock;
use App\Models\Report;
use App\Models\User;
use App\Models\UserWarning;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Component;

new #[Layout('layouts::base')] #[On('ban-changed')] class extends Component
{
    /**
     * The user being viewed.
     */
    public User $user;

    /**
     * Mount the component.
     */
    public function mount(int $userId, string $slug): void
    {
        $this->user = $this->getUser($userId);

        $this->enforceCanonicalSlug($this->user, $slug);

        Gate::authorize('view', $this->user);

        $this->handleBannedUser();
    }

    /**
     * Mount the component.
     */
    public function getUser(int $userId): User
    {
        return User::query()->findOrFail($userId);
    }

    /**
     * Get the total mod count visible to the current user.
     */
    public function getModCount(): int
    {
        return $this->user->visibleModsFor(auth()->user())->count('mods.id');
    }

    /**
     * Get the total addon count visible to the current user.
     */
    public function getAddonCount(): int
    {
        return $this->user->visibleAddonsFor(auth()->user())->count('addons.id');
    }

    #[Computed]
    public function isIgnoringContent(): bool
    {
        return auth()->user()?->ignoredUsers()->where('ignored_user_id', $this->user->id)->exists() ?? false;
    }

    public function stopIgnoringContent(): void
    {
        auth()->user()?->unignoreUser($this->user);

        $this->redirect(route('user.show', ['userId' => $this->user->id, 'slug' => $this->user->slug]), navigate: true);
    }

    /**
     * Get the active ban for the user.
     */
    public function getActiveBan(): ?Ban
    {
        return auth()->user()?->isModOrAdmin() ? $this->user->banInForce() : null;
    }

    /**
     * Warnings the viewer may see; owners get active ones without the reason or issuer.
     *
     * @return Collection<int, UserWarning>|null
     */
    public function visibleWarnings(): ?Collection
    {
        $viewer = auth()->user();

        if (! $viewer?->can('viewWarnings', $this->user)) {
            return null;
        }

        $warnings = $viewer->isModOrAdmin()
            ? $this->user->warnings()->with(['issuedBy', 'ban'])->latest()->get()
            : $this->user->warnings()->active()->latest()->get(['id', 'user_id', 'user_message', 'created_at', 'expires_at']);

        return $warnings->isEmpty() ? null : $warnings;
    }

    /**
     * Blocks the viewer may see; owners get them without the reason or who placed them.
     *
     * @return Collection<int, PublishingBlock>|null
     */
    public function visiblePublishingBlocks(): ?Collection
    {
        $viewer = auth()->user();

        if (! $viewer?->can('viewPublishingBlocks', $this->user)) {
            return null;
        }

        $blocks = $viewer->isModOrAdmin()
            ? $this->user->publishingBlocks()->with('blockedBy')->oldest('id')->get()
            : $this->user->publishingBlocks()->oldest('id')->get(['id', 'user_id', 'kind', 'created_at']);

        return $blocks->isEmpty() ? null : $blocks;
    }

    /**
     * Resolve the robots meta directive for this profile. Profiles with no publicly visible mods or addons are marked
     * noindex so the large pool of content-less accounts stays out of the search index, matching the authors sitemap.
     * The public viewpoint (null viewer) is used so the verdict is the same for a guest crawler and the owner.
     */
    public function getRobots(): ?string
    {
        $hasPublicContent = $this->user->visibleModsFor(null)->exists()
            || $this->user->visibleAddonsFor(null)->exists();

        return $hasPublicContent ? null : 'noindex,follow';
    }

    /**
     * Get view data.
     *
     * @return array<string, mixed>
     */
    public function with(): array
    {
        return [
            'user' => $this->user,
            'openGraphImage' => $this->user->profile_photo_path,
            'modCount' => $this->getModCount(),
            'addonCount' => $this->getAddonCount(),
            'activeBan' => $this->getActiveBan(),
            'robots' => $this->getRobots(),
            'warnings' => $this->visibleWarnings(),
            'publishingBlocks' => $this->visiblePublishingBlocks(),
            'viewerIsModOrAdmin' => (bool) auth()->user()?->isModOrAdmin(),
            'showModerationMenu' => Gate::any(['warn', 'ban'], $this->user) || Gate::allows('viewAny', Report::class),
        ];
    }

    /**
     * Handle displaying profile for banned users.
     */
    protected function handleBannedUser(): void
    {
        // Load bans relationship to check ban status
        $this->user->loadMissing('bans');

        // If user is not banned, continue normally
        if ($this->user->isNotBanned()) {
            return;
        }

        // Get the current viewer
        $viewer = Auth::user();

        // If viewer is admin or moderator, they can see the profile with ban info
        if ($viewer && $viewer->isModOrAdmin()) {
            return;
        }

        // For guests and normal users, redirect to banned user page
        $activeBan = $this->user->banInForce();

        // Flash ban expiry date to session if available
        if ($activeBan instanceof Ban && $activeBan->getAttribute('expired_at')) {
            session()->flash('ban_expires_at', $activeBan->getAttribute('expired_at'));
        }

        $this->redirectRoute('user.banned', navigate: true);
    }

    /**
     * Redirect to the canonical slug route if the given slug is incorrect.
     */
    protected function enforceCanonicalSlug(User $user, string $slug): void
    {
        if ($user->slug !== $slug) {
            $this->redirectRoute('user.show', [
                'userId' => $user->id,
                'slug' => $user->slug,
            ]);
        }
    }
};
