<?php

declare(strict_types=1);

namespace App\Traits\Livewire;

use App\Enums\TrackingEventType;
use App\Facades\Track;
use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\User;
use App\Services\ModeratorChatService;
use App\Services\ReportActionService;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/** @phpstan-ignore trait.unused */
trait ModeratesAddon
{
    use IssuesModerationWarnings;
    use RefusesWhileChecked;

    /**
     * Delete the addon. Will automatically synchronize the listing.
     */
    public function deleteAddon(Addon $addon, string $route = '', string $reason = '', string $userMessage = '', ?int $reportId = null, bool $resolveReport = false, bool $warn = false, ?int $warnUserId = null): void
    {
        $this->authorize('delete', $addon);

        // Only flag as moderation action if the current user is a mod/admin acting on someone else's content
        $user = Auth::user();
        $isModerationAction = $user && $addon->staffModeration($user, null);

        // Captured before the delete: the co-author links may not survive it
        $chats = resolve(ModeratorChatService::class);
        $recipients = $isModerationAction ? $chats->recipientsFor($addon) : new Collection;

        if ($isModerationAction) {
            $this->validateAddonModeration($reason, $userMessage, $recipients);
        }

        $target = $this->moderationWarnTarget($addon, $warn && $isModerationAction, $warnUserId);

        $result = resolve(ReportActionService::class)->linkWhile($reportId, $resolveReport, $reason, function () use ($addon, $isModerationAction, $reason, $chats, $recipients, $userMessage, $target): void {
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

            $this->issueModerationWarning($target, $reason, $userMessage);
        });

        if ($warning = $result?->warning()) {
            Flux::toast(text: $warning, variant: 'warning');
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
    public function deleteAddonVersion(AddonVersion $version, string $reason = '', string $userMessage = '', ?int $reportId = null, bool $resolveReport = false, bool $warn = false, ?int $warnUserId = null): void
    {
        $this->authorize('delete', $version);

        if ($this->refuseWhileChecked($version)) {
            return;
        }

        // Only flag as moderation action if the current user is a mod/admin acting on someone else's content
        $user = Auth::user();
        $isModerationAction = $user && $version->addon->staffModeration($user, null);

        $chats = resolve(ModeratorChatService::class);
        $recipients = $isModerationAction ? $chats->recipientsFor($version) : new Collection;

        if ($isModerationAction) {
            $this->validateAddonModeration($reason, $userMessage, $recipients);
        }

        $target = $this->moderationWarnTarget($version, $warn && $isModerationAction, $warnUserId);

        $result = resolve(ReportActionService::class)->linkWhile($reportId, $resolveReport, $reason, function () use ($version, $isModerationAction, $reason, $chats, $recipients, $userMessage, $target): void {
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

            $this->issueModerationWarning($target, $reason, $userMessage);
        });

        if ($warning = $result?->warning()) {
            Flux::toast(text: $warning, variant: 'warning');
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
