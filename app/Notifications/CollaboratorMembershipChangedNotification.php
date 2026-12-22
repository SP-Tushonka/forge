<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Contracts\Presentable;
use App\Enums\CollaboratorMembershipChange;
use App\Enums\NotificationColorRole;
use App\Notifications\Messages\NotificationMailMessage;
use App\Support\DataTransferObjects\HeadlineSegment;
use App\Support\DataTransferObjects\NotificationPresentation;
use App\Traits\ThrottlesOutboundEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notification;

final class CollaboratorMembershipChangedNotification extends Notification implements Presentable, ShouldQueue
{
    use Queueable;
    use ThrottlesOutboundEmail;

    /**
     * @param  list<string>  $granted  Permission labels the member gained.
     * @param  list<string>  $revoked  Permission labels the member lost.
     */
    public function __construct(
        public CollaboratorMembershipChange $change,
        public string $subjectName,
        public string $subjectUrl,
        public array $granted = [],
        public array $revoked = [],
        public ?string $reason = null,
    ) {}

    public static function presentDatabaseNotification(DatabaseNotification $record): NotificationPresentation
    {
        /** @var array{change?: string, subject_name?: string, subject_url?: string, granted?: list<string>, revoked?: list<string>, reason?: ?string} $data */
        $data = $record->data;

        $change = CollaboratorMembershipChange::tryFrom($data['change'] ?? '') ?? CollaboratorMembershipChange::PermissionsChanged;
        $reason = $data['reason'] ?? null;
        $removed = $change === CollaboratorMembershipChange::Removed;

        $preview = $reason !== null && $reason !== '' ? $reason : self::changeSummary($data['granted'] ?? [], $data['revoked'] ?? []);

        return new NotificationPresentation(
            iconName: $removed ? 'user-minus' : 'key',
            iconColorRole: $removed ? NotificationColorRole::Red : NotificationColorRole::Blue,
            headline: [
                HeadlineSegment::strong(__('Team membership')),
                HeadlineSegment::muted(' - '),
                HeadlineSegment::accent($data['subject_name'] ?? ''),
            ],
            summary: $change->subject($data['subject_name'] ?? ''),
            preview: $preview,
            previewQuoted: $reason !== null && $reason !== '',
            url: $removed ? null : ($data['subject_url'] ?? null),
        );
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $this->change === CollaboratorMembershipChange::Removed ? ['database', 'mail'] : ['database'];
    }

    public function toMail(object $notifiable): NotificationMailMessage
    {
        $subject = $this->change->subject($this->subjectName);

        $message = (new NotificationMailMessage)
            ->subject($subject)
            ->greeting($subject)
            ->line('['.$this->subjectName.']('.$this->subjectUrl.')');

        if ($this->reason !== null && $this->reason !== '') {
            $message->line('**'.__('Reason').':** '.$this->reason);
        }

        return $message;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'change' => $this->change->value,
            'subject_name' => $this->subjectName,
            'subject_url' => $this->subjectUrl,
            'granted' => $this->granted,
            'revoked' => $this->revoked,
            'reason' => $this->reason,
        ];
    }

    /**
     * @param  list<string>  $granted
     * @param  list<string>  $revoked
     */
    private static function changeSummary(array $granted, array $revoked): ?string
    {
        $parts = [];
        if ($granted !== []) {
            $parts[] = __('Granted: :list', ['list' => implode(', ', $granted)]);
        }

        if ($revoked !== []) {
            $parts[] = __('Revoked: :list', ['list' => implode(', ', $revoked)]);
        }

        return $parts === [] ? null : implode('. ', $parts);
    }
}
