<?php

declare(strict_types=1);

use App\Models\Addon;
use App\Models\Mod;
use App\Models\User;
use App\Services\EndorsementService;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    /**
     * Either 'mod' or 'addon'.
     */
    #[Locked]
    public string $kind;

    #[Locked]
    public int $endorsableId;

    public function mount(string $kind, int $endorsableId): void
    {
        $this->kind = $kind;
        $this->endorsableId = $endorsableId;

        Gate::authorize('view', $this->endorsable);
    }

    /**
     * Re-authorize on every subsequent request, so a snapshot minted while the subject was visible stops being
     * served the moment it is taken down.
     */
    public function hydrate(): void
    {
        Gate::authorize('view', $this->endorsable);
    }

    #[Computed]
    public function endorsable(): Mod|Addon
    {
        return match ($this->kind) {
            'mod' => Mod::query()->findOrFail($this->endorsableId),
            'addon' => Addon::query()->withoutGlobalScopes()->findOrFail($this->endorsableId),
            default => abort(404),
        };
    }

    /**
     * Whether the viewer's endorsement currently stands.
     */
    #[Computed]
    public function isEndorsed(): bool
    {
        $user = Auth::user();

        return $user instanceof User
            && resolve(EndorsementService::class)->isEndorsedBy($user, $this->endorsable);
    }

    /**
     * Why the viewer may not endorse, or null when they may.
     *
     * Rendered into a disabled button's tooltip so the refusal is explained before the click rather than as a 403
     * after it.
     */
    #[Computed]
    public function denialReason(): ?string
    {
        if (! Auth::check()) {
            return null;
        }

        $response = Gate::inspect('endorse', $this->endorsable);

        return $response->allowed() ? null : $response->message();
    }

    public function toggle(): void
    {
        Gate::authorize('view', $this->endorsable);

        $user = Auth::user();
        if (! $user instanceof User) {
            return;
        }

        $response = Gate::inspect('endorse', $this->endorsable);
        if ($response->denied()) {
            Flux::toast(
                heading: __('Cannot endorse'),
                text: $response->message() ?? match ($this->kind) {
                    'addon' => __('You cannot endorse this addon.'),
                    default => __('You cannot endorse this mod.'),
                },
                variant: 'danger',
            );

            return;
        }

        if (! $this->withinRateLimit($user)) {
            return;
        }

        $endorsed = resolve(EndorsementService::class)->toggle($user, $this->endorsable);

        unset($this->isEndorsed, $this->denialReason);

        $this->dispatch('endorsement-changed', kind: $this->kind, id: $this->endorsableId, endorsed: $endorsed);

        Flux::toast(
            heading: $endorsed ? __('Endorsed') : __('Endorsement withdrawn'),
            text: match ($this->kind) {
                'addon' => $endorsed
                    ? __('Thanks for endorsing this addon.')
                    : __('Your endorsement of this addon has been withdrawn.'),
                default => $endorsed
                    ? __('Thanks for endorsing this mod.')
                    : __('Your endorsement of this mod has been withdrawn.'),
            },
            variant: 'success',
        );
    }

    /**
     * Throttle the toggle against click spam. Staff are exempt. Mods and addons deliberately share one bucket.
     */
    private function withinRateLimit(User $user): bool
    {
        if ($user->isModOrAdmin()) {
            return true;
        }

        $key = 'mod-endorsement:'.$user->id;

        if (RateLimiter::tooManyAttempts($key, config()->integer('endorsements.rate_limiting.max_attempts', 20))) {
            Flux::toast(
                heading: __('Slow down'),
                text: __('You are endorsing too quickly. Please wait :seconds seconds and try again.', [
                    'seconds' => RateLimiter::availableIn($key),
                ]),
                variant: 'warning',
            );

            return false;
        }

        RateLimiter::hit($key, config()->integer('endorsements.rate_limiting.duration_seconds', 60));

        return true;
    }
};
