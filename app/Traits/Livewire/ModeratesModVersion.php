<?php

declare(strict_types=1);

namespace App\Traits\Livewire;

use App\Enums\TrackingEventType;
use App\Facades\Track;
use App\Models\ModVersion;
use App\Services\ModeratorChatService;
use App\Services\ReportActionService;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/** @phpstan-ignore trait.unused */
trait ModeratesModVersion
{
    use IssuesModerationWarnings;
    use RefusesWhileChecked;

    /**
     * Delete the mod version. Will automatically synchronize the listing.
     */
    public function deleteModVersion(ModVersion $version, string $reason = '', string $userMessage = '', ?int $reportId = null, bool $resolveReport = false, bool $warn = false, ?int $warnUserId = null): void
    {
        $this->authorize('delete', $version);

        if ($this->refuseWhileChecked($version)) {
            return;
        }

        // Only flag as moderation action if the current user is a mod/admin acting on someone else's content
        $user = Auth::user();
        $isModerationAction = $user && $version->mod->staffModeration($user, null);

        $chats = resolve(ModeratorChatService::class);
        $recipients = $isModerationAction ? $chats->recipientsFor($version) : new Collection;

        if ($isModerationAction) {
            Validator::make(['reason' => $reason, 'userMessage' => $userMessage], array_filter([
                'reason' => 'required|string|max:1000',
                'userMessage' => $recipients->isNotEmpty() ? 'required|string|max:1000' : null,
            ]))->validate();
        }

        $target = $this->moderationWarnTarget($version, $warn && $isModerationAction, $warnUserId);

        $result = resolve(ReportActionService::class)->linkWhile($reportId, $resolveReport, $reason, function () use ($version, $isModerationAction, $reason, $chats, $recipients, $userMessage, $target): void {
            $event = Track::eventSync(
                TrackingEventType::VERSION_DELETE,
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

        Flux::toast(heading: 'Version Deleted', text: 'The mod version has been successfully deleted.', variant: 'success');
    }
}
