<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Enums\TrackingEventType;
use App\Facades\Track;
use App\Models\Mod;
use App\Services\License\CustomLicenseVerificationService;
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
 * @property-read Mod $mod
 */
new class extends Component
{
    use LinksModerationReport;
    use ModerationActionMenu;
    use WarnsResponsibleUser;

    /**
     * The mod ID.
     */
    #[Locked]
    public int $modId;

    /**
     * Cached mod properties for quick access.
     */
    #[Locked]
    public string $modName;

    /**
     * Whether the mod is featured.
     */
    #[Locked]
    public bool $modFeatured;

    /**
     * Whether the mod is disabled.
     */
    #[Locked]
    public bool $modDisabled;

    /**
     * Whether the mod is published.
     */
    #[Locked]
    public bool $modPublished;

    /**
     * The publish date for the mod.
     */
    public ?string $publishedAtDate = null;

    /**
     * The publish time for the mod.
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
     * The route name of the current page on initialization of the component.
     */
    #[Locked]
    public string $routeName = '';

    /**
     * Is this mod card is in the featured section of the homepage. Changing the featured state in this context requires
     * processing the action through the homepage component so the listing can be updated.
     */
    #[Locked]
    public bool $homepageFeatured = false;

    /**
     * Initialize the component with optimized data.
     */
    public function mount(int $modId, string $modName, bool $modFeatured, bool $modDisabled, bool $modPublished, bool $homepageFeatured = false): void
    {
        $this->modId = $modId;
        $this->modName = $modName;
        $this->modFeatured = $modFeatured;
        $this->modDisabled = $modDisabled;
        $this->modPublished = $modPublished;
        $this->homepageFeatured = $homepageFeatured;
        $this->routeName = request()->route()?->getName() ?? '';
    }

    /**
     * Get the mod model instance.
     */
    #[Computed]
    public function mod(): Mod
    {
        return Mod::query()
            ->withoutGlobalScopes()
            ->select(['id', 'name', 'slug', 'description', 'featured', 'disabled', 'published_at', 'license_unpublished_at', 'pre_block_published_at', 'owner_id', 'license_id'])
            ->with(['owner:id,name', 'memberships.grants'])
            ->findOrFail($this->modId);
    }

    /**
     * Shared by every modal here, so it follows the widest case: deleting, which is moderation for staff who aren't the
     * owner. Staff on the team may see the field for an action that isn't logged as moderation.
     */
    #[Computed]
    public function showModerationReason(): bool
    {
        $user = Auth::user();

        return $user && $this->mod->staffModeration($user, null);
    }

    /**
     * Staff acting on someone else's mod also write its authors a message, when it has any.
     */
    #[Computed]
    public function showModerationUserMessage(): bool
    {
        return $this->showModerationReason && resolve(ModeratorChatService::class)->recipientsFor($this->mod)->isNotEmpty();
    }

    /**
     * Features the mod.
     */
    public function feature(): void
    {
        $mod = $this->mod;

        $this->authorize('feature', $mod);

        $this->withModerationReport($this->moderationReason, function () use ($mod): void {
            $mod->featured = true;
            $mod->save();

            Track::eventSync(TrackingEventType::MOD_FEATURE, $mod, isModerationAction: true, reason: $this->moderationReason ?: null);
        });

        $this->modFeatured = true;
        $this->clearPermissionCache(sprintf('mod.%d.permissions.%s', $this->modId, (string) Auth::id()));

        $this->dispatch('mod-updated.'.$this->modId, featured: true);

        Flux::toast(heading: 'Mod Featured', text: 'The mod has been successfully featured.', variant: 'success');

        $this->moderationReason = '';
        $this->moderationUserMessage = '';
        $this->resetModerationReport();
        $this->menuOpen = false;
    }

    /**
     * Unfeatures the mod.
     */
    public function unfeature(): void
    {
        $mod = $this->mod;

        $this->authorize('unfeature', $mod);

        $this->withModerationReport($this->moderationReason, function () use ($mod): void {
            $mod->featured = false;
            $mod->save();

            Track::eventSync(TrackingEventType::MOD_UNFEATURE, $mod, isModerationAction: true, reason: $this->moderationReason ?: null);
        });

        $this->modFeatured = false;
        $this->clearPermissionCache(sprintf('mod.%d.permissions.%s', $this->modId, (string) Auth::id()));

        // Dispatch event to update ribbon
        $this->dispatch('mod-updated.'.$this->modId, featured: false);

        Flux::toast(heading: 'Mod Unfeatured', text: 'The mod has been successfully unfeatured.', variant: 'success');

        $this->moderationReason = '';
        $this->moderationUserMessage = '';
        $this->resetModerationReport();
        $this->menuOpen = false;
    }

    /**
     * Disables the mod.
     */
    public function disable(): void
    {
        $mod = $this->mod;

        $this->authorize('disable', $mod);

        if ($this->refuseRepeatDisable($mod->disabled)) {
            $this->modDisabled = true;

            return;
        }

        $this->validateModerationReason();
        $this->validateModerationUserMessage();
        $target = $this->moderationWarnTarget($mod, $this->moderationWarn && $this->showModerationReason, $this->moderationWarnUserId);

        $this->withModerationReport($this->moderationReason, function () use ($mod, $target): void {
            $mod->disabled = true;
            $mod->save();

            // Only flag as moderation action if the current user is a mod/admin acting on someone else's content
            $user = Auth::user();
            $isModerationAction = $user && $mod->staffModeration($user, null);

            $event = Track::eventSync(TrackingEventType::MOD_DISABLE, $mod, isModerationAction: $isModerationAction, reason: $isModerationAction ? ($this->moderationReason ?: null) : null);

            if ($isModerationAction && $this->showModerationUserMessage) {
                resolve(ModeratorChatService::class)->postActionEntry($event, $mod, $this->moderationUserMessage);
            }

            $this->issueModerationWarning($target, $this->moderationReason, $this->moderationUserMessage);
        });

        $this->modDisabled = true;
        $this->clearPermissionCache(sprintf('mod.%d.permissions.%s', $this->modId, (string) Auth::id()));

        // Dispatch event to update ribbon
        $this->dispatch('mod-updated.'.$this->modId, disabled: true);

        Flux::toast(heading: 'Mod Disabled', text: 'The mod has been successfully disabled.', variant: 'success');

        $this->moderationReason = '';
        $this->moderationUserMessage = '';
        $this->resetModerationReport();
        $this->resetModerationWarning();
        $this->menuOpen = false;
    }

    /**
     * Enables the mod.
     */
    public function enable(): void
    {
        $mod = $this->mod;

        $this->authorize('enable', $mod);
        $this->validateModerationReason();
        $this->validateModerationUserMessage();

        $this->withModerationReport($this->moderationReason, function () use ($mod): void {
            $mod->disabled = false;
            $mod->save();

            // Only flag as moderation action if the current user is a mod/admin acting on someone else's content
            $user = Auth::user();
            $isModerationAction = $user && $mod->staffModeration($user, null);

            $event = Track::eventSync(TrackingEventType::MOD_ENABLE, $mod, isModerationAction: $isModerationAction, reason: $isModerationAction ? ($this->moderationReason ?: null) : null);

            if ($isModerationAction && $this->showModerationUserMessage) {
                resolve(ModeratorChatService::class)->postActionEntry($event, $mod, $this->moderationUserMessage);
            }
        });

        $this->modDisabled = false;
        $this->clearPermissionCache(sprintf('mod.%d.permissions.%s', $this->modId, (string) Auth::id()));

        // Dispatch event to update ribbon
        $this->dispatch('mod-updated.'.$this->modId, disabled: false);

        Flux::toast(heading: 'Mod Enabled', text: 'The mod has been successfully enabled.', variant: 'success');

        $this->moderationReason = '';
        $this->moderationUserMessage = '';
        $this->resetModerationReport();
        $this->menuOpen = false;
    }

    /**
     * Publishes the mod with a specified date.
     */
    public function publish(CustomLicenseVerificationService $customLicense): void
    {
        $dateTimeString = $this->publishedAtDate ? $this->publishedAtDate.' '.($this->publishedAtTime ?? '00:00') : null;
        $publishedDate = $dateTimeString ? Date::parse($dateTimeString) : now();
        $mod = $this->mod;

        $this->authorize('publish', $mod);

        $user = Auth::user();
        $mod->loadMissing(['license', 'sourceCodeLinks']);

        if ($user === null || ! $customLicense->permitsPublishing($mod, $user)) {
            Flux::toast(heading: 'License not verified', text: CustomLicenseVerificationService::FAILURE_MESSAGE, variant: 'danger');

            $this->moderationReason = '';
            $this->moderationUserMessage = '';
            $this->resetModerationReport();

            return;
        }

        $this->withModerationReport($this->moderationReason, function () use ($mod, $user, $publishedDate): void {
            $mod->published_at = $publishedDate;
            $mod->save();

            // Only flag as moderation action if the current user is a mod/admin acting on someone else's content
            $isModerationAction = $mod->staffModeration($user, CollaboratorPermission::EditDetails);

            Track::eventSync(TrackingEventType::MOD_PUBLISH, $mod, isModerationAction: $isModerationAction, reason: $isModerationAction ? ($this->moderationReason ?: null) : null);
        });

        $this->modPublished = true;
        $this->clearPermissionCache(sprintf('mod.%d.permissions.%s', $this->modId, (string) Auth::id()));

        // Dispatch event to update ribbon
        $this->dispatch('mod-updated.'.$this->modId, published: true);

        Flux::toast(heading: 'Mod Published', text: 'The mod has been successfully published.', variant: 'success');

        $this->moderationReason = '';
        $this->moderationUserMessage = '';
        $this->resetModerationReport();
        $this->menuOpen = false;
    }

    /**
     * Unpublishes the mod.
     */
    public function unpublish(): void
    {
        $mod = $this->mod;

        $this->authorize('unpublish', $mod);

        $this->withModerationReport($this->moderationReason, function () use ($mod): void {
            $mod->published_at = null;
            $mod->save();

            // Only flag as moderation action if the current user is a mod/admin acting on someone else's content
            $user = Auth::user();
            $isModerationAction = $user && $mod->staffModeration($user, CollaboratorPermission::EditDetails);

            Track::eventSync(TrackingEventType::MOD_UNPUBLISH, $mod, isModerationAction: $isModerationAction, reason: $isModerationAction ? ($this->moderationReason ?: null) : null);
        });

        $this->modPublished = false;
        $this->clearPermissionCache(sprintf('mod.%d.permissions.%s', $this->modId, (string) Auth::id()));

        // Dispatch event to update ribbon
        $this->dispatch('mod-updated.'.$this->modId, published: false);

        Flux::toast(heading: 'Mod Unpublished', text: 'The mod has been successfully unpublished.', variant: 'success');

        $this->moderationReason = '';
        $this->moderationUserMessage = '';
        $this->resetModerationReport();
        $this->menuOpen = false;
    }
};
