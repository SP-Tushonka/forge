<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Enums\TrackingEventType;
use App\Facades\Track;
use App\Models\Addon;
use App\Models\User;
use App\Services\ModeratorChatService;
use App\Traits\Livewire\LinksModerationReport;
use App\Traits\Livewire\ModerationActionMenu;
use App\Traits\Livewire\WarnsResponsibleUser;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * @property-read Addon $addon
 */
new class extends Component
{
    use LinksModerationReport;
    use ModerationActionMenu;
    use WarnsResponsibleUser;

    /**
     * The addon ID.
     */
    #[Locked]
    public int $addonId;

    /**
     * Cached addon properties for quick access.
     */
    #[Locked]
    public string $addonName;

    /**
     * Whether the addon is disabled.
     */
    #[Locked]
    public bool $addonDisabled;

    /**
     * Whether the addon is published.
     */
    #[Locked]
    public bool $addonPublished;

    /**
     * Whether the addon is detached.
     */
    #[Locked]
    public bool $addonDetached;

    /**
     * The publish date for the addon.
     */
    public ?string $publishedAtDate = null;

    /**
     * The publish time for the addon.
     */
    public ?string $publishedAtTime = null;

    /**
     * The reason for moderation actions.
     */
    public string $moderationReason = '';

    /**
     * The message the addon's authors receive from Moderator.
     */
    public string $moderationUserMessage = '';

    /**
     * The route name of the current page on initialization of the component.
     */
    #[Locked]
    public string $routeName = '';

    /**
     * Initialize the component with optimized data.
     */
    public function mount(int $addonId, string $addonName, bool $addonDisabled = false, bool $addonPublished = false, bool $addonDetached = false): void
    {
        $this->addonId = $addonId;
        $this->addonName = $addonName;
        $this->addonDisabled = $addonDisabled;
        $this->addonPublished = $addonPublished;
        $this->addonDetached = $addonDetached;
        $this->routeName = request()->route()?->getName() ?? '';
    }

    /**
     * Get the addon model instance.
     */
    #[Computed]
    public function addon(): Addon
    {
        return Addon::query()
            ->withoutGlobalScopes()
            ->select(['id', 'name', 'slug', 'description', 'disabled', 'published_at', 'pre_block_published_at', 'owner_id', 'detached_at', 'mod_id'])
            ->with(['owner:id,name', 'memberships.grants', 'mod', 'mod.memberships.grants'])
            ->findOrFail($this->addonId);
    }

    /**
     * Shared by every modal except attach and detach, so it follows the widest case: deleting, which is moderation for
     * staff who aren't the owner. Staff on the team may see the field for an action that isn't logged as moderation.
     */
    #[Computed]
    public function showModerationReason(): bool
    {
        $user = Auth::user();

        return $user && $this->addon->staffModeration($user, null);
    }

    /**
     * Attaching and detaching are judged on the parent mod, so their modals have a reason field of their own.
     */
    #[Computed]
    public function showAttachModerationReason(): bool
    {
        $user = Auth::user();

        return $user && $this->moderatesParentMod($user);
    }

    /**
     * Staff acting on someone else's addon also write its authors a message, when it has any.
     */
    #[Computed]
    public function showModerationUserMessage(): bool
    {
        return $this->showModerationReason && resolve(ModeratorChatService::class)->recipientsFor($this->addon)->isNotEmpty();
    }

    /**
     * Disables the addon.
     */
    public function disable(): void
    {
        $addon = $this->addon;

        $this->authorize('disable', $addon);

        if ($this->refuseRepeatDisable($addon->disabled)) {
            $this->addonDisabled = true;

            return;
        }

        $this->validateModerationReason();
        $this->validateModerationUserMessage();
        $target = $this->moderationWarnTarget($addon, $this->moderationWarn && $this->showModerationReason, $this->moderationWarnUserId);

        $this->withModerationReport($this->moderationReason, function () use ($addon, $target): void {
            $addon->disabled = true;
            $addon->save();

            // Only flag as moderation action if the current user is a mod/admin acting on someone else's content
            $user = Auth::user();
            $isModerationAction = $user && $addon->staffModeration($user, null);

            $event = Track::eventSync(TrackingEventType::ADDON_DISABLE, $addon, isModerationAction: $isModerationAction, reason: $isModerationAction ? ($this->moderationReason ?: null) : null);

            if ($isModerationAction && $this->showModerationUserMessage) {
                resolve(ModeratorChatService::class)->postActionEntry($event, $addon, $this->moderationUserMessage);
            }

            $this->issueModerationWarning($target, $this->moderationReason, $this->moderationUserMessage);
        });

        $this->addonDisabled = true;
        $this->clearPermissionCache(sprintf('addon.%d.permissions.%s', $this->addonId, (string) Auth::id()));

        // Dispatch event to update ribbon
        $this->dispatch('addon-updated.'.$this->addonId, disabled: true);

        Flux::toast(heading: 'Addon Disabled', text: 'The addon has been successfully disabled.', variant: 'success');

        $this->moderationReason = '';
        $this->moderationUserMessage = '';
        $this->resetModerationReport();
        $this->resetModerationWarning();
        $this->menuOpen = false;
    }

    /**
     * Enables the addon.
     */
    public function enable(): void
    {
        $addon = $this->addon;

        $this->authorize('enable', $addon);
        $this->validateModerationReason();
        $this->validateModerationUserMessage();

        $this->withModerationReport($this->moderationReason, function () use ($addon): void {
            $addon->disabled = false;
            $addon->save();

            // Only flag as moderation action if the current user is a mod/admin acting on someone else's content
            $user = Auth::user();
            $isModerationAction = $user && $addon->staffModeration($user, null);

            $event = Track::eventSync(TrackingEventType::ADDON_ENABLE, $addon, isModerationAction: $isModerationAction, reason: $isModerationAction ? ($this->moderationReason ?: null) : null);

            if ($isModerationAction && $this->showModerationUserMessage) {
                resolve(ModeratorChatService::class)->postActionEntry($event, $addon, $this->moderationUserMessage);
            }
        });

        $this->addonDisabled = false;
        $this->clearPermissionCache(sprintf('addon.%d.permissions.%s', $this->addonId, (string) Auth::id()));

        // Dispatch event to update ribbon
        $this->dispatch('addon-updated.'.$this->addonId, disabled: false);

        Flux::toast(heading: 'Addon Enabled', text: 'The addon has been successfully enabled.', variant: 'success');

        $this->moderationReason = '';
        $this->moderationUserMessage = '';
        $this->resetModerationReport();
        $this->menuOpen = false;
    }

    /**
     * Publishes the addon with a specified date.
     */
    public function publish(): void
    {
        $dateTimeString = $this->publishedAtDate ? $this->publishedAtDate.' '.($this->publishedAtTime ?? '00:00') : null;
        $publishedDate = $dateTimeString ? Date::parse($dateTimeString) : now();
        $addon = $this->addon;

        $this->authorize('publish', $addon);

        $this->withModerationReport($this->moderationReason, function () use ($addon, $publishedDate): void {
            $addon->published_at = $publishedDate;
            $addon->save();

            // Only flag as moderation action if the current user is a mod/admin acting on someone else's content
            $user = Auth::user();
            $isModerationAction = $user && $addon->staffModeration($user, CollaboratorPermission::EditDetails);

            Track::eventSync(TrackingEventType::ADDON_PUBLISH, $addon, isModerationAction: $isModerationAction, reason: $isModerationAction ? ($this->moderationReason ?: null) : null);
        });

        $this->addonPublished = true;
        $this->clearPermissionCache(sprintf('addon.%d.permissions.%s', $this->addonId, (string) Auth::id()));

        // Dispatch event to update ribbon
        $this->dispatch('addon-updated.'.$this->addonId, published: true);

        Flux::toast(heading: 'Addon Published', text: 'The addon has been successfully published.', variant: 'success');

        $this->moderationReason = '';
        $this->moderationUserMessage = '';
        $this->resetModerationReport();
        $this->menuOpen = false;
    }

    /**
     * Unpublishes the addon.
     */
    public function unpublish(): void
    {
        $addon = $this->addon;

        $this->authorize('unpublish', $addon);

        $this->withModerationReport($this->moderationReason, function () use ($addon): void {
            $addon->published_at = null;
            $addon->save();

            // Only flag as moderation action if the current user is a mod/admin acting on someone else's content
            $user = Auth::user();
            $isModerationAction = $user && $addon->staffModeration($user, CollaboratorPermission::EditDetails);

            Track::eventSync(TrackingEventType::ADDON_UNPUBLISH, $addon, isModerationAction: $isModerationAction, reason: $isModerationAction ? ($this->moderationReason ?: null) : null);
        });

        $this->addonPublished = false;
        $this->clearPermissionCache(sprintf('addon.%d.permissions.%s', $this->addonId, (string) Auth::id()));

        // Dispatch event to update ribbon
        $this->dispatch('addon-updated.'.$this->addonId, published: false);

        Flux::toast(heading: 'Addon Unpublished', text: 'The addon has been successfully unpublished.', variant: 'success');

        $this->moderationReason = '';
        $this->moderationUserMessage = '';
        $this->resetModerationReport();
        $this->menuOpen = false;
    }

    /**
     * Attaches the addon to its parent mod.
     */
    public function attach(): void
    {
        $addon = $this->addon;

        $this->authorize('attach', $addon);
        $this->validateAttachModerationReason();

        $this->withModerationReport($this->moderationReason, function () use ($addon): void {
            $addon->detached_at = null;
            $addon->detached_by_user_id = null;
            $addon->save();

            // Reindex for the attachment. searchable() skips the shouldBeSearchable() check.
            if ($addon->refresh()->shouldBeSearchable()) {
                $addon->searchable();
            }

            // Only flag as moderation action if the current user is a mod/admin acting on someone else's content
            $user = Auth::user();
            $isModerationAction = $user && $this->moderatesParentMod($user);

            Track::eventSync(TrackingEventType::ADDON_ATTACH, $addon, isModerationAction: $isModerationAction, reason: $isModerationAction ? ($this->moderationReason ?: null) : null);
        });

        $this->addonDetached = false;
        $this->clearPermissionCache(sprintf('addon.%d.permissions.%s', $this->addonId, (string) Auth::id()));

        Flux::toast(heading: 'Addon Attached', text: 'The addon has been successfully attached.', variant: 'success');

        $this->moderationReason = '';
        $this->moderationUserMessage = '';
        $this->resetModerationReport();
        $this->menuOpen = false;
    }

    /**
     * Detaches the addon from its parent mod.
     */
    public function detach(): void
    {
        $addon = $this->addon;

        $this->authorize('detach', $addon);
        $this->validateAttachModerationReason();

        $this->withModerationReport($this->moderationReason, function () use ($addon): void {
            $addon->detached_at = now();
            $addon->detached_by_user_id = (int) auth()->id();
            $addon->save();

            // Reindex for the detachment. searchable() skips the shouldBeSearchable() check.
            if ($addon->refresh()->shouldBeSearchable()) {
                $addon->searchable();
            }

            // Only flag as moderation action if the current user is a mod/admin acting on someone else's content
            $user = Auth::user();
            $isModerationAction = $user && $this->moderatesParentMod($user);

            Track::eventSync(TrackingEventType::ADDON_DETACH, $addon, isModerationAction: $isModerationAction, reason: $isModerationAction ? ($this->moderationReason ?: null) : null);
        });

        $this->addonDetached = true;
        $this->clearPermissionCache(sprintf('addon.%d.permissions.%s', $this->addonId, (string) auth()->id()));

        Flux::toast(heading: 'Addon Detached', text: 'The addon has been successfully detached.', variant: 'success');

        $this->moderationReason = '';
        $this->moderationUserMessage = '';
        $this->resetModerationReport();
        $this->menuOpen = false;
    }

    private function validateAttachModerationReason(): void
    {
        if ($this->showAttachModerationReason) {
            $this->validate(['moderationReason' => 'required|string|max:1000']);
        }
    }

    /**
     * Attaching and detaching are authorized on the parent mod, so moderation is judged there too.
     */
    private function moderatesParentMod(User $user): bool
    {
        return $this->addon->mod?->staffModeration($user, CollaboratorPermission::ManageAddons) ?? false;
    }
};
