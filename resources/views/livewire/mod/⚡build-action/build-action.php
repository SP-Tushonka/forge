<?php

declare(strict_types=1);

use App\Enums\TrackingEventType;
use App\Facades\Track;
use App\Models\ModVersionBuild;
use App\Services\ModeratorChatService;
use App\Traits\Livewire\LinksModerationReport;
use App\Traits\Livewire\ModerationActionMenu;
use App\Traits\Livewire\RefreshesCheckLock;
use App\Traits\Livewire\RefusesWhileChecked;
use App\Traits\Livewire\WarnsResponsibleUser;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * @property-read ModVersionBuild $build
 */
new class extends Component
{
    use LinksModerationReport;
    use ModerationActionMenu;
    use RefreshesCheckLock;
    use RefusesWhileChecked;
    use WarnsResponsibleUser;

    #[Locked]
    public int $buildId;

    #[Locked]
    public int $versionId;

    #[Locked]
    public int $modId;

    #[Locked]
    public string $buildLabel;

    #[Locked]
    public string $versionNumber;

    #[Locked]
    public bool $buildDisabled;

    /**
     * The reason for moderation actions.
     */
    public string $moderationReason = '';

    /**
     * The message the mod's authors receive from Moderator.
     */
    public string $moderationUserMessage = '';

    public function mount(int $buildId, int $versionId, int $modId, string $buildLabel, string $versionNumber, bool $buildDisabled): void
    {
        $this->buildId = $buildId;
        $this->versionId = $versionId;
        $this->modId = $modId;
        $this->buildLabel = $buildLabel;
        $this->versionNumber = $versionNumber;
        $this->buildDisabled = $buildDisabled;
    }

    #[Computed]
    public function build(): ModVersionBuild
    {
        return ModVersionBuild::with(['modVersion.mod.owner:id', 'modVersion.mod.memberships.grants'])
            ->findOrFail($this->buildId);
    }

    #[Computed]
    public function lockedByCheck(): bool
    {
        return $this->build->isLockedFor(Auth::user());
    }

    /**
     * Shared by every modal here, so it follows the widest case: removing, which is moderation for staff who aren't the
     * owner. Staff on the team may see the field for an action that isn't logged as moderation.
     */
    #[Computed]
    public function showModerationReason(): bool
    {
        $user = Auth::user();

        return $user && $this->build->modVersion->mod->staffModeration($user, null);
    }

    /**
     * Staff acting on someone else's mod also write its authors a message, when it has any.
     */
    #[Computed]
    public function showModerationUserMessage(): bool
    {
        return $this->showModerationReason && resolve(ModeratorChatService::class)->recipientsFor($this->build)->isNotEmpty();
    }

    /**
     * @return array<string, bool>
     */
    #[Computed(persist: true)]
    public function permissions(): array
    {
        $user = auth()->user();
        if (! $user) {
            return [];
        }

        return Cache::remember(
            $this->permissionCacheKey(),
            60, // Seconds
            fn (): array => [
                'update' => Gate::allows('update', $this->build),
                'delete' => Gate::allows('delete', $this->build),
                'disable' => Gate::allows('disable', $this->build),
                'enable' => Gate::allows('enable', $this->build),
            ],
        );
    }

    /**
     * Removes the build.
     */
    public function remove(): void
    {
        $build = $this->build;

        $this->authorize('delete', $build);

        if ($this->refuseWhileChecked($build)) {
            $this->resetModeration();

            return;
        }

        $this->validateModerationReason();
        $this->validateModerationUserMessage();
        $target = $this->moderationWarnTarget($build, $this->moderationWarn && $this->showModerationReason, $this->moderationWarnUserId);

        $this->withModerationReport($this->moderationReason, function () use ($build, $target): void {
            $user = Auth::user();
            $isModerationAction = $user && $build->modVersion->mod->staffModeration($user, null);

            $event = Track::eventSync(TrackingEventType::BUILD_DELETE, $build, isModerationAction: $isModerationAction, reason: $isModerationAction ? ($this->moderationReason ?: null) : null);

            if ($isModerationAction && $this->showModerationUserMessage) {
                resolve(ModeratorChatService::class)->postActionEntry($event, $build, $this->moderationUserMessage);
            }

            $build->delete();

            $this->issueModerationWarning($target, $this->moderationReason, $this->moderationUserMessage);
        });

        $this->clearPermissionCache($this->permissionCacheKey());

        $this->dispatch('mod-builds-updated');

        Flux::toast(heading: __('Build Removed'), text: __('The :label build was removed.', ['label' => $this->buildLabel]), variant: 'success');

        $this->resetModeration();
    }

    /**
     * Disables the build.
     */
    public function disable(): void
    {
        $this->setDisabled(true);
    }

    /**
     * Enables the build.
     */
    public function enable(): void
    {
        $this->setDisabled(false);
    }

    private function setDisabled(bool $disabled): void
    {
        $build = $this->build;

        $this->authorize($disabled ? 'disable' : 'enable', $build);
        $this->validateModerationReason();
        $this->validateModerationUserMessage();
        $target = $disabled ? $this->moderationWarnTarget($build, $this->moderationWarn && $this->showModerationReason, $this->moderationWarnUserId) : null;

        $this->withModerationReport($this->moderationReason, function () use ($build, $disabled, $target): void {
            $build->disabled = $disabled;
            $build->save();

            $user = Auth::user();
            $isModerationAction = $user && $build->modVersion->mod->staffModeration($user, null);

            $event = Track::eventSync($disabled ? TrackingEventType::BUILD_DISABLE : TrackingEventType::BUILD_ENABLE, $build, isModerationAction: $isModerationAction, reason: $isModerationAction ? ($this->moderationReason ?: null) : null);

            if ($isModerationAction && $this->showModerationUserMessage) {
                resolve(ModeratorChatService::class)->postActionEntry($event, $build, $this->moderationUserMessage);
            }

            $this->issueModerationWarning($target, $this->moderationReason, $this->moderationUserMessage);
        });

        $this->buildDisabled = $disabled;
        $this->clearPermissionCache($this->permissionCacheKey());

        $this->dispatch('mod-builds-updated');

        Flux::toast(
            heading: $disabled ? __('Build Disabled') : __('Build Enabled'),
            text: match (true) {
                $disabled => __('Players can no longer see or download the :label build.', ['label' => $this->buildLabel]),
                $build->isHeld() => __('It goes public once it passes the file check.'),
                default => __('Players can see and download the :label build again.', ['label' => $this->buildLabel]),
            },
            variant: 'success',
        );

        $this->resetModeration();
    }

    private function permissionCacheKey(): string
    {
        return sprintf('mod_version_build.%d.permissions.%s', $this->buildId, (string) Auth::id());
    }

    private function resetModeration(): void
    {
        $this->moderationReason = '';
        $this->moderationUserMessage = '';
        $this->resetModerationReport();
        $this->resetModerationWarning();
        $this->menuOpen = false;
    }
};
