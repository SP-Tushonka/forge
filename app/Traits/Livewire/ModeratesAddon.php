<?php

declare(strict_types=1);

namespace App\Traits\Livewire;

use App\Enums\TrackingEventType;
use App\Facades\Track;
use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\User;
use App\Services\ModeratorChatService;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/** @phpstan-ignore trait.unused */
trait ModeratesAddon
{
    /**
     * Delete the addon. Will automatically synchronize the listing.
     */
    public function deleteAddon(Addon $addon, string $route = '', string $reason = '', string $userMessage = ''): void
    {
        $this->authorize('delete', $addon);

        // Only flag as moderation action if the current user is a mod/admin acting on someone else's content
        $user = Auth::user();
        $isModerationAction = $user && ! $addon->isAuthorOrOwner($user) && $user->isModOrAdmin();

        // Captured before the delete: the co-author links may not survive it
        $chats = resolve(ModeratorChatService::class);
        $recipients = $isModerationAction ? $chats->recipientsFor($addon) : collect();

        if ($isModerationAction) {
            $this->validateAddonModeration($reason, $userMessage, $recipients);
        }

        $event = Track::eventSync(
            TrackingEventType::ADDON_DELETE,
            $addon,
            isModerationAction: $isModerationAction,
            reason: $isModerationAction ? ($reason ?: null) : null
        );

        $addon->delete();

        if ($recipients->isNotEmpty()) {
            $chats->postActionEntry($event, $addon, $userMessage, $recipients);
        }

        Flux::toast(heading: 'Addon Deleted', text: 'The addon has been successfully deleted.', variant: 'success');

        // Redirect to the parent mod page if the addon was deleted from the detail page.
        if ($route === 'addon.show' && $addon->mod) {
            $this->redirectRoute('mod.show', [$addon->mod->id, $addon->mod->slug], navigate: true);
        }
    }

    /**
     * Delete the addon version. Will automatically synchronize the listing.
     */
    public function deleteAddonVersion(AddonVersion $version, string $reason = '', string $userMessage = ''): void
    {
        $this->authorize('delete', $version);

        // Only flag as moderation action if the current user is a mod/admin acting on someone else's content
        $user = Auth::user();
        $isModerationAction = $user && ! $version->addon->isAuthorOrOwner($user) && $user->isModOrAdmin();

        $chats = resolve(ModeratorChatService::class);
        $recipients = $isModerationAction ? $chats->recipientsFor($version) : collect();

        if ($isModerationAction) {
            $this->validateAddonModeration($reason, $userMessage, $recipients);
        }

        $event = Track::eventSync(
            TrackingEventType::ADDON_VERSION_DELETE,
            $version,
            isModerationAction: $isModerationAction,
            reason: $isModerationAction ? ($reason ?: null) : null
        );

        $version->delete();

        if ($recipients->isNotEmpty()) {
            $chats->postActionEntry($event, $version, $userMessage, $recipients);
        }

        Flux::toast(heading: 'Version Deleted', text: 'The addon version has been successfully deleted.', variant: 'success');
    }

    /**
     * Staff must say why, and must write the authors a message when there is anyone to send it to.
     *
     * @param  Collection<int, User>  $recipients
     */
    private function validateAddonModeration(string $reason, string $userMessage, Collection $recipients): void
    {
        Validator::make(['reason' => $reason, 'userMessage' => $userMessage], array_filter([
            'reason' => 'required|string|max:1000',
            'userMessage' => $recipients->isNotEmpty() ? 'required|string|max:1000' : null,
        ]))->validate();
    }
}
