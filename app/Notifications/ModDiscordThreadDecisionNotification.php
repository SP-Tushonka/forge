<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Contracts\Presentable;
use App\Enums\ModDiscordThreadStatus;
use App\Enums\NotificationColorRole;
use App\Models\User;
use App\Notifications\Messages\NotificationMailMessage;
use App\Support\DataTransferObjects\HeadlineSegment;
use App\Support\DataTransferObjects\NotificationPresentation;
use App\Traits\ThrottlesOutboundEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notification;

final class ModDiscordThreadDecisionNotification extends Notification implements Presentable, ShouldQueue
{
    use Queueable;
    use ThrottlesOutboundEmail;

    /**
     * Plain values, not the request model: the queue worker has no logged-in user, so the mod relation would go
     * through PublishedScope and come back null for an unpublished mod.
     */
    public function __construct(
        public ModDiscordThreadStatus $status,
        public string $modName,
        public string $modUrl,
        public ?string $reason = null,
    ) {}

    public static function presentDatabaseNotification(DatabaseNotification $record): NotificationPresentation
    {
        /** @var array{status?: string, mod_name?: string, reason?: ?string} $data */
        $data = $record->data;

        $status = ModDiscordThreadStatus::tryFrom($data['status'] ?? '');
        $modName = $data['mod_name'] ?? '';
        $reason = $data['reason'] ?? null;

        return new NotificationPresentation(
            iconName: $status === ModDiscordThreadStatus::Approved ? 'check-circle' : ($status === ModDiscordThreadStatus::Denied ? 'x-circle' : 'no-symbol'),
            iconColorRole: $status === ModDiscordThreadStatus::Approved ? NotificationColorRole::Blue : NotificationColorRole::Red,
            headline: [
                HeadlineSegment::strong(__('Discord thread')),
                HeadlineSegment::muted(' - '),
                HeadlineSegment::accent($modName),
            ],
            summary: self::subject($status, $modName),
            preview: $reason !== null && $reason !== '' ? $reason : null,
            previewQuoted: true,
        );
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        $channels = ['database'];

        if ($notifiable instanceof User && $notifiable->email_moderation_notifications_enabled) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    public function toMail(object $notifiable): NotificationMailMessage
    {
        $subject = self::subject($this->status, $this->modName);

        $message = (new NotificationMailMessage)
            ->subject($subject)
            ->greeting($subject)
            ->line($this->status === ModDiscordThreadStatus::Approved
                ? 'The thread now shows on your mod page.'
                : 'A moderator made this decision about the Discord thread on your mod.');

        if (filled($this->reason)) {
            $message->line('**Reason given by staff:** '.$this->reason);
        }

        return $message->action('Edit Mod', $this->modUrl);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'status' => $this->status->value,
            'mod_name' => $this->modName,
            'mod_url' => $this->modUrl,
            'reason' => $this->reason,
        ];
    }

    private static function subject(?ModDiscordThreadStatus $status, string $modName): string
    {
        return match ($status) {
            ModDiscordThreadStatus::Approved => 'The Discord thread for '.$modName.' was approved',
            ModDiscordThreadStatus::Denied => 'The Discord thread for '.$modName.' was denied',
            default => 'The Discord thread for '.$modName.' was removed',
        };
    }
}
