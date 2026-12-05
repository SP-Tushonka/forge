<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Contracts\Presentable;
use App\Enums\NotificationColorRole;
use App\Support\DataTransferObjects\HeadlineSegment;
use App\Support\DataTransferObjects\NotificationPresentation;
use App\Traits\ThrottlesOutboundEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notification;

final class CollaboratorInvitationAnsweredNotification extends Notification implements Presentable, ShouldQueue
{
    use Queueable;
    use ThrottlesOutboundEmail;

    public function __construct(
        public string $subjectName,
        public string $subjectUrl,
        public string $inviteeName,
        public bool $accepted,
    ) {}

    public static function presentDatabaseNotification(DatabaseNotification $record): NotificationPresentation
    {
        /** @var array{subject_name?: string, subject_url?: string, invitee_name?: string, accepted?: bool} $data */
        $data = $record->data;

        $subjectName = $data['subject_name'] ?? '';
        $inviteeName = $data['invitee_name'] ?? '';
        $accepted = (bool) ($data['accepted'] ?? false);

        return new NotificationPresentation(
            iconName: $accepted ? 'check-circle' : 'x-circle',
            iconColorRole: $accepted ? NotificationColorRole::Blue : NotificationColorRole::Gray,
            headline: [
                HeadlineSegment::strong(__('Team invitation')),
                HeadlineSegment::muted(' - '),
                HeadlineSegment::accent($subjectName),
            ],
            summary: $accepted
                ? __(':user accepted your invitation to join the team of ":subject"', ['user' => $inviteeName, 'subject' => $subjectName])
                : __(':user declined your invitation to join the team of ":subject"', ['user' => $inviteeName, 'subject' => $subjectName]),
            url: $data['subject_url'] ?? null,
        );
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'subject_name' => $this->subjectName,
            'subject_url' => $this->subjectUrl,
            'invitee_name' => $this->inviteeName,
            'accepted' => $this->accepted,
        ];
    }
}
