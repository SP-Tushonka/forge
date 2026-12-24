<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Enums\TrackingEventType;
use App\Facades\Track;
use App\Models\ModVersion;
use App\Services\ModeratorChatService;
use App\Traits\Livewire\LinksModerationReport;
use App\Traits\Livewire\ModerationActionMenu;
use App\Traits\Livewire\RefreshesCheckLock;
use App\Traits\Livewire\WarnsResponsibleUser;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * @property-read ModVersion $version
 */
new class extends Component
{
    use LinksModerationReport;
    use ModerationActionMenu;
    use RefreshesCheckLock;
    use WarnsResponsibleUser;

    /**
     * The version ID.
     */
    #[Locked]
    public int $versionId;

    /**
     * The mod ID.
     */
    #[Locked]
    public int $modId;

    /**
     * Cached version properties for quick access.
     */
    #[Locked]
    public string $versionNumber;

    /**
     * Whether the version is disabled.
     */
    #[Locked]
    public bool $versionDisabled;

    /**
     * Whether the version is published.
     */
    #[Locked]
    public bool $versionPublished;

    /**
     * The publish date for the version.
     */
    public ?string $publishedAtDate = null;

    /**
     * The publish time for the version.
     */
    public ?string $publishedAtTime = null;

    /**
     * The reason for moderation actions.
     */
    public string $moderationReason = '';

    /**
     * The message the mod's authors receive from Moderator.
     */
    public string $moderationUserMessage = '';

    /**
     * Initialize the component with optimized data.
     */
    public function mount(int $versionId, int $modId, string $versionNumber, bool $versionDisabled, bool $versionPublished): void
    {
        $this->versionId = $versionId;
        $this->modId = $modId;
        $this->versionNumber = $versionNumber;
        $this->versionDisabled = $versionDisabled;
        $this->versionPublished = $versionPublished;
    }

    /**
     * Get the version model instance.
     */
    #[Computed]
    public function version(): ModVersion
    {
        return ModVersion::query()
            ->select(['id', 'version', 'description', 'link', 'verification_status', 'disabled', 'held_at', 'published_at', 'mod_id', 'spt_version_constraint'])
            ->with(['mod', 'mod.owner:id', 'mod.memberships.grants'])
            ->findOrFail($this->versionId);
    }

    #[Computed]
    public function lockedByCheck(): bool
    {
        return $this->version->isLockedFor(Auth::user());
    }

    /**
     * Shared by every modal here, so it follows the widest case: deleting, which is moderation for staff who aren't the
     * owner. Staff on the team may see the field for an action that isn't logged as moderation.
     */
    #[Computed]
    public function showModerationReason(): bool
    {
        $user = Auth::user();

        return $user && $this->version->mod->staffModeration($user, null);
    }

    /**
     * Staff acting on someone else's mod version also write the mod's authors a message, when it has any.
     */
    #[Computed]
    public function showModerationUserMessage(): bool
    {
        return $this->showModerationReason && resolve(ModeratorChatService::class)->recipientsFor($this->version)->isNotEmpty();
    }

    /**
     * Get cached permissions for the current user.
     *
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
            sprintf('mod_version.%d.permissions.%s', $this->versionId, $user->id),
            60, // Seconds
            fn (): array => [
                'viewActions' => Gate::allows('viewActions', [$this->version->mod, $this->version->mod]),
                'update' => Gate::allows('update', $this->version),
                'delete' => Gate::allows('delete', $this->version),
                'disable' => Gate::allows('disable', $this->version),
                'enable' => Gate::allows('enable', $this->version),
                'publish' => Gate::allows('publish', $this->version),
                'unpublish' => Gate::allows('unpublish', $this->version),
                'isModOrAdmin' => $user->isModOrAdmin(),
            ],
        );
    }

    /**
     * Disables the version.
     */
    public function disable(): void
    {
        $version = $this->version;

        $this->authorize('disable', $version);

        if ($this->refuseRepeatDisable($version->disabled)) {
            $this->versionDisabled = true;

            return;
        }

        $this->validateModerationReason();
        $this->validateModerationUserMessage();
        $target = $this->moderationWarnTarget($version, $this->moderationWarn && $this->showModerationReason, $this->moderationWarnUserId);

        $this->withModerationReport($this->moderationReason, function () use ($version, $target): void {
            $version->disabled = true;
            $version->save();

            // Only flag as moderation action if the current user is a mod/admin acting on someone else's content
            $user = Auth::user();
            $isModerationAction = $user && $version->mod->staffModeration($user, null);

            $event = Track::eventSync(TrackingEventType::VERSION_DISABLE, $version, isModerationAction: $isModerationAction, reason: $isModerationAction ? ($this->moderationReason ?: null) : null);

            if ($isModerationAction && $this->showModerationUserMessage) {
                resolve(ModeratorChatService::class)->postActionEntry($event, $version, $this->moderationUserMessage);
            }

            $this->issueModerationWarning($target, $this->moderationReason, $this->moderationUserMessage);
        });

        $this->versionDisabled = true;
        $this->clearPermissionCache(sprintf('mod_version.%d.permissions.%s', $this->versionId, (string) Auth::id()));

        $this->dispatch('mod-version-updated.'.$this->versionId, disabled: true);

        Flux::toast(heading: 'Version Disabled', text: 'The mod version has been successfully disabled.', variant: 'success');

        $this->moderationReason = '';
        $this->moderationUserMessage = '';
        $this->resetModerationReport();
        $this->resetModerationWarning();
        $this->menuOpen = false;
    }

    /**
     * Enables the version.
     */
    public function enable(): void
    {
        $version = $this->version;

        $this->authorize('enable', $version);
        $this->validateModerationReason();
        $this->validateModerationUserMessage();

        $this->withModerationReport($this->moderationReason, function () use ($version): void {
            $version->disabled = false;
            $version->save();

            // Only flag as moderation action if the current user is a mod/admin acting on someone else's content
            $user = Auth::user();
            $isModerationAction = $user && $version->mod->staffModeration($user, null);

            $event = Track::eventSync(TrackingEventType::VERSION_ENABLE, $version, isModerationAction: $isModerationAction, reason: $isModerationAction ? ($this->moderationReason ?: null) : null);

            if ($isModerationAction && $this->showModerationUserMessage) {
                resolve(ModeratorChatService::class)->postActionEntry($event, $version, $this->moderationUserMessage);
            }
        });

        $this->versionDisabled = false;
        $this->clearPermissionCache(sprintf('mod_version.%d.permissions.%s', $this->versionId, (string) Auth::id()));

        $this->dispatch('mod-version-updated.'.$this->versionId, disabled: false);

        Flux::toast(heading: 'Version Enabled', text: 'The mod version has been successfully enabled.', variant: 'success');

        $this->moderationReason = '';
        $this->moderationUserMessage = '';
        $this->resetModerationReport();
        $this->menuOpen = false;
    }

    /**
     * Publishes the version with a specified date.
     */
    public function publish(): void
    {
        $dateTimeString = $this->publishedAtDate ? $this->publishedAtDate.' '.($this->publishedAtTime ?? '00:00') : null;
        $publishedDate = $dateTimeString ? Date::parse($dateTimeString) : now();
        $version = $this->version;

        $this->authorize('publish', $version);

        $this->withModerationReport($this->moderationReason, function () use ($version, $publishedDate): void {
            $version->published_at = $publishedDate;
            $version->save();

            // Only flag as moderation action if the current user is a mod/admin acting on someone else's content
            $user = Auth::user();
            $isModerationAction = $user && $version->mod->staffModeration($user, CollaboratorPermission::ManageVersions);

            Track::eventSync(TrackingEventType::VERSION_PUBLISH, $version, isModerationAction: $isModerationAction, reason: $isModerationAction ? ($this->moderationReason ?: null) : null);
        });

        $this->versionPublished = true;
        $this->clearPermissionCache(sprintf('mod_version.%d.permissions.%s', $this->versionId, (string) Auth::id()));

        $this->dispatch('mod-version-updated.'.$this->versionId, published: true);

        Flux::toast(heading: 'Version Published', text: 'The mod version has been successfully published.', variant: 'success');

        $this->moderationReason = '';
        $this->moderationUserMessage = '';
        $this->resetModerationReport();
        $this->menuOpen = false;
    }

    /**
     * Unpublishes the version.
     */
    public function unpublish(): void
    {
        $version = $this->version;

        $this->authorize('unpublish', $version);

        $this->withModerationReport($this->moderationReason, function () use ($version): void {
            $version->published_at = null;
            $version->save();

            // Only flag as moderation action if the current user is a mod/admin acting on someone else's content
            $user = Auth::user();
            $isModerationAction = $user && $version->mod->staffModeration($user, CollaboratorPermission::ManageVersions);

            Track::eventSync(TrackingEventType::VERSION_UNPUBLISH, $version, isModerationAction: $isModerationAction, reason: $isModerationAction ? ($this->moderationReason ?: null) : null);
        });

        $this->versionPublished = false;
        $this->clearPermissionCache(sprintf('mod_version.%d.permissions.%s', $this->versionId, (string) Auth::id()));

        $this->dispatch('mod-version-updated.'.$this->versionId, published: false);

        Flux::toast(heading: 'Version Unpublished', text: 'The mod version has been successfully unpublished.', variant: 'success');

        $this->moderationReason = '';
        $this->moderationUserMessage = '';
        $this->resetModerationReport();
        $this->menuOpen = false;
    }
};
