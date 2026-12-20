<?php

declare(strict_types=1);

namespace App\Traits\Livewire;

use App\Enums\TrackingEventType;
use App\Facades\Track;
use App\Models\Mod;
use App\Services\ModeratorChatService;
use App\Services\ReportActionService;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/** @phpstan-ignore trait.unused */
trait ModeratesMod
{
    use IssuesModerationWarnings;

    /**
     * Delete the mod. Will automatically synchronize the listing.
     */
    public function deleteMod(Mod $mod, string $route = '', string $reason = '', string $userMessage = '', ?int $reportId = null, bool $resolveReport = false, bool $warn = false, ?int $warnUserId = null): void
    {
        $this->authorize('delete', $mod);

        // Only flag as moderation action if the current user is a mod/admin acting on someone else's content
        $user = Auth::user();
        $isModerationAction = $user && $mod->staffModeration($user, null);

        // Captured before the delete: the co-author links may not survive it
        $chats = resolve(ModeratorChatService::class);
        $recipients = $isModerationAction ? $chats->recipientsFor($mod) : new Collection;

        if ($isModerationAction) {
            Validator::make(['reason' => $reason, 'userMessage' => $userMessage], array_filter([
                'reason' => 'required|string|max:1000',
                'userMessage' => $recipients->isNotEmpty() ? 'required|string|max:1000' : null,
            ]))->validate();
        }

        $target = $this->moderationWarnTarget($mod, $warn && $isModerationAction, $warnUserId);

        $result = resolve(ReportActionService::class)->linkWhile($reportId, $resolveReport, $reason, function () use ($mod, $isModerationAction, $reason, $chats, $recipients, $userMessage, $target): void {
            $event = Track::eventSync(
                TrackingEventType::MOD_DELETE,
                $mod,
                isModerationAction: $isModerationAction,
                reason: $isModerationAction ? ($reason ?: null) : null
            );

            $mod->delete();

            if ($recipients->isNotEmpty()) {
                $chats->postActionEntry($event, $mod, $userMessage, $recipients);
            }

            $this->issueModerationWarning($target, $reason, $userMessage);
        });

        if ($warning = $result?->warning()) {
            Flux::toast(text: $warning, variant: 'warning');
        }

        Flux::toast(heading: 'Mod Deleted', text: 'The mod has been successfully deleted.', variant: 'success');

        // Redirect to the listing if the mod was deleted from the detail page.
        if ($route === 'mod.show') {
            $this->redirectRoute('mods', navigate: true);
        }
    }

    /**
     * Remove the featured flag from the mod. Will automatically synchronize the listing. This should only be used in
     * the context of the homepage featured section; otherwise, use the moderation->unfeature method.
     */
    public function unfeatureMod(Mod $mod, string $reason = '', ?int $reportId = null, bool $resolveReport = false): void
    {
        $this->authorize('unfeature', $mod);

        $result = resolve(ReportActionService::class)->linkWhile($reportId, $resolveReport, $reason, function () use ($mod, $reason): void {
            $mod->featured = false;
            $mod->save();

            Track::eventSync(
                TrackingEventType::MOD_UNFEATURE,
                $mod,
                isModerationAction: true,
                reason: $reason ?: null
            );
        });

        if ($warning = $result?->warning()) {
            Flux::toast(text: $warning, variant: 'warning');
        }

        Flux::toast(heading: 'Mod Unfeatured', text: 'The mod has been successfully unfeatured.', variant: 'success');
    }
}
