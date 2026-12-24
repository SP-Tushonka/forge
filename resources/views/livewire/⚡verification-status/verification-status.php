<?php

declare(strict_types=1);

use App\Enums\VerificationStatus;
use App\Facades\CachedGate;
use App\Models\AddonVersion;
use App\Models\ModVersionBuild;
use App\Models\Scopes\PublishedScope;
use App\Models\User;
use App\Models\VerificationResult;
use App\Services\Verification\BuildHoldService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * @property-read ModVersionBuild|AddonVersion|null $version
 * @property-read bool $canManage
 * @property-read VerificationResult|null $latestResult
 * @property-read VerificationStatus|null $displayStatus
 * @property-read bool $isEligible
 * @property-read bool $isActive
 * @property-read string|null $holdState
 * @property-read string $tooltip
 * @property-read string $shieldIcon
 * @property-read string $shieldVariant
 * @property-read string $shieldClasses
 */
new class extends Component
{
    /**
     * The ID of the verifiable model.
     */
    #[Locked]
    public int $verifiableId;

    /**
     * The class name of the verifiable model.
     */
    #[Locked]
    public string $verifiableType;

    /**
     * The name of the flyout modal that shows the verification details.
     */
    #[Locked]
    public string $modalName;

    /**
     * The suffix used in verification event names for this version.
     */
    #[Locked]
    public string $eventKey;

    /**
     * Whether the build was held, and a check locking it, when last rendered.
     */
    #[Locked]
    public bool $held = false;

    #[Locked]
    public bool $checking = false;

    /**
     * Initializes the component when it's first mounted.
     */
    public function mount(int $verifiableId, string $verifiableType, string $modalName): void
    {
        abort_unless(in_array($verifiableType, [ModVersionBuild::class, AddonVersion::class], true), 404);

        $this->verifiableId = $verifiableId;
        $this->verifiableType = $verifiableType;
        $this->modalName = $modalName;
        $this->eventKey = ($verifiableType === ModVersionBuild::class ? 'mod-version-build-' : 'addon-version-').$verifiableId;
        $this->held = $this->version?->isHeld() ?? false;
        $this->checking = $this->isChecking();
    }

    /**
     * Get the event listeners.
     *
     * @return array<string, string>
     */
    public function getListeners(): array
    {
        $listeners = ['verification-submitted.'.$this->eventKey => 'refreshStatus'];

        // Guests get no Echo instance (registerEcho.js), so declaring the channel would only log a console warning.
        if (Auth::check()) {
            $slug = $this->verifiableType === ModVersionBuild::class ? 'mod-version-build' : 'addon-version';
            $listeners[sprintf('echo:verification.%s.%d,VerificationResultUpdated', $slug, $this->verifiableId)] = 'refreshStatus';
        }

        return $listeners;
    }

    /**
     * Refresh the badge after a check was submitted or moved on. The builds list and action menus follow the hold and the
     * lock, so they are told when either changes.
     */
    public function refreshStatus(): void
    {
        unset($this->version, $this->latestResult, $this->displayStatus, $this->isActive, $this->holdState);

        $held = $this->version?->isHeld() ?? false;
        $checking = $this->isChecking();

        if ($held !== $this->held || $checking !== $this->checking) {
            $this->held = $held;
            $this->checking = $checking;
            $this->dispatch('mod-builds-updated');
        }
    }

    /**
     * Get the verifiable model instance.
     */
    #[Computed]
    public function version(): ModVersionBuild|AddonVersion|null
    {
        return match ($this->verifiableType) {
            ModVersionBuild::class => ModVersionBuild::query()->find($this->verifiableId),
            AddonVersion::class => AddonVersion::query()->find($this->verifiableId),
            default => null,
        };
    }

    /**
     * Whether the current user can manage verification for this version and see every run state.
     */
    #[Computed]
    public function canManage(): bool
    {
        return $this->version !== null && CachedGate::allows('submitVerification', $this->version);
    }

    /**
     * Get the latest verification result for the version, regardless of status.
     */
    #[Computed]
    public function latestResult(): ?VerificationResult
    {
        return VerificationResult::query()
            ->when(
                $this->verifiableType === ModVersionBuild::class,
                fn (Builder $query): Builder => $query->where('mod_version_build_id', $this->verifiableId),
                fn (Builder $query): Builder => $query->where('verifiable_type', $this->verifiableType)->where('verifiable_id', $this->verifiableId),
            )
            ->latest('id')
            ->first();
    }

    /**
     * Get the publicly visible status: the last completed run's status while a re-run of the same file is queued or
     * running, otherwise the latest run's status, falling back to the version's denormalized status. Null means the
     * version is unverified, which only renders for users who can manage verification.
     */
    #[Computed]
    public function displayStatus(): ?VerificationStatus
    {
        $version = $this->version;

        if ($version === null) {
            return null;
        }

        if ($this->isActive) {
            $completed = $version->latestCompletedVerificationResult;

            if ($completed !== null && $completed->download_url === $version->link) {
                return $completed->status;
            }
        }

        return $this->latestResult->status ?? $version->verification_status;
    }

    /**
     * Whether the version can be submitted for verification at all (builds require a modern SPT range).
     */
    #[Computed]
    public function isEligible(): bool
    {
        $version = $this->version;

        if ($version === null) {
            return false;
        }

        return ! $version instanceof ModVersionBuild || $version->isEligibleForVerification();
    }

    /**
     * Whether the latest verification run is queued or running.
     */
    #[Computed]
    public function isActive(): bool
    {
        return in_array($this->latestResult?->status, [VerificationStatus::Pending, VerificationStatus::Running], true);
    }

    /**
     * Why the file is hidden from the public: checking, failed or retrying. Null when it isn't held or the viewer is
     * neither staff nor on the team.
     */
    #[Computed]
    public function holdState(): ?string
    {
        $version = $this->version;

        $heldAt = $version?->held_at;

        if ($version === null || $heldAt === null || ! $this->isTeamOrStaff($version)) {
            return null;
        }

        if ($this->isActive) {
            return 'checking';
        }

        $latest = $version->latestCompletedVerificationResult;

        if ($latest?->status === VerificationStatus::Failed
            && $latest->completed_at?->gte($heldAt) === true
            && resolve(BuildHoldService::class)->appliesTo($latest, $version)) {
            return 'failed';
        }

        // The hourly retry skips disabled files, so promising one would be wrong.
        $disabled = $version->disabled || ($version instanceof ModVersionBuild && $version->modVersion->disabled);

        return $disabled ? null : 'retrying';
    }

    /**
     * Get the tooltip text for the displayed status, noting an in-progress re-run when a completed status is shown.
     */
    #[Computed]
    public function tooltip(): string
    {
        $label = match ($this->displayStatus) {
            VerificationStatus::Pending => __('Verification Pending'),
            VerificationStatus::Running => __('Verification Running'),
            VerificationStatus::Passed => __('Passed Verification'),
            VerificationStatus::Failed => __('Failed Verification'),
            VerificationStatus::Error => __('Verification Error'),
            null => __('Unverified'),
        };

        $showsCompletedStatus = ! in_array($this->displayStatus, [VerificationStatus::Pending, VerificationStatus::Running, null], true);

        return $this->isActive && $showsCompletedStatus
            ? $label.' ('.__('Re-verification in progress').')'
            : $label;
    }

    /**
     * Get the shield icon name for the displayed status.
     */
    #[Computed]
    public function shieldIcon(): string
    {
        return match ($this->displayStatus) {
            VerificationStatus::Pending, VerificationStatus::Running => 'shield-ellipsis',
            VerificationStatus::Passed => 'shield-check',
            VerificationStatus::Failed => 'shield-x',
            VerificationStatus::Error => 'shield-alert',
            null => 'shield-question-mark',
        };
    }

    /**
     * Get the shield icon variant for the displayed status.
     */
    #[Computed]
    public function shieldVariant(): string
    {
        return $this->displayStatus === VerificationStatus::Passed ? 'solid' : 'outline';
    }

    /**
     * Get the shield color and hover classes for the displayed status.
     */
    #[Computed]
    public function shieldClasses(): string
    {
        return match ($this->displayStatus) {
            VerificationStatus::Pending => 'text-gray-400 transition hover:text-gray-300',
            VerificationStatus::Running => 'animate-pulse text-blue-400 transition hover:text-blue-300',
            VerificationStatus::Passed => 'text-blue-400 transition hover:text-blue-300 hover:drop-shadow-[0_0_8px_rgba(96,165,250,0.9)]',
            VerificationStatus::Failed => 'text-red-500 transition hover:text-red-400 hover:drop-shadow-[0_0_8px_rgba(248,113,113,0.9)]',
            VerificationStatus::Error => 'text-amber-500 transition hover:text-amber-400',
            null => 'text-gray-500 transition hover:text-gray-400',
        };
    }

    /**
     * Only a running check can lock, so the query is skipped for every other row.
     */
    private function isChecking(): bool
    {
        return $this->isActive && $this->version?->isBeingChecked() === true;
    }

    private function isTeamOrStaff(ModVersionBuild|AddonVersion $version): bool
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return false;
        }

        if ($user->isModOrAdmin()) {
            return true;
        }

        $owner = $version instanceof ModVersionBuild ? $version->modVersion->mod() : $version->addon();

        return $owner->withoutGlobalScope(PublishedScope::class)->first()?->isCollaborator($user) === true;
    }
};
