<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Contracts\Presentable;
use App\Enums\CollaboratorPermission;
use App\Enums\NotificationColorRole;
use App\Models\CollaboratorInvitation;
use App\Models\Mod;
use App\Models\User;
use App\Notifications\Messages\NotificationMailMessage;
use App\Support\DataTransferObjects\HeadlineSegment;
use App\Support\DataTransferObjects\NotificationPresentation;
use App\Traits\ThrottlesOutboundEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notification;

final class CollaboratorInvitationNotification extends Notification implements Presentable, ShouldQueue
{
    use Queueable;
    use ThrottlesOutboundEmail;

    /**
     * An invite cancelled or answered before the worker runs drops its notice instead of failing the job.
     */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public CollaboratorInvitation $invitation) {}

    public static function presentDatabaseNotification(DatabaseNotification $record): NotificationPresentation
    {
        /** @var array{invitation_id?: int, subject_name?: string, inviter_name?: string, permissions?: list<string>} $data */
        $data = $record->data;

        $subjectName = $data['subject_name'] ?? '';
        $inviterName = $data['inviter_name'] ?? '';
        $permissions = $data['permissions'] ?? [];

        return new NotificationPresentation(
            iconName: 'user-plus',
            iconColorRole: NotificationColorRole::Blue,
            headline: [
                HeadlineSegment::strong(__('Team invitation')),
                HeadlineSegment::muted(' - '),
                HeadlineSegment::accent($subjectName),
            ],
            summary: __(':user invited you to join the team of ":subject"', ['user' => $inviterName, 'subject' => $subjectName]),
            preview: $permissions === [] ? null : implode(', ', $permissions),
            previewQuoted: false,
            url: isset($data['invitation_id']) ? route('collaborator-invitations.show', $data['invitation_id']) : null,
        );
    }

    /**
     * An on-demand notifiable has no database channel.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof User ? ['database', 'mail'] : ['mail'];
    }

    public function toMail(object $notifiable): NotificationMailMessage
    {
        $subjectName = $this->subjectName();
        $subject = __(':user invited you to join the team of ":subject"', ['user' => $this->inviterName(), 'subject' => $subjectName]);

        $message = (new NotificationMailMessage)
            ->subject($subject)
            ->greeting($subject)
            ->line('**'.($this->invitation->authorable instanceof Mod ? __('Mod') : __('Addon')).':** '.$subjectName);

        $permissions = $this->permissionLabels();
        if ($permissions !== []) {
            $message->line('**'.__('Offered permissions').':** '.implode(', ', $permissions));
        }

        return $message
            ->action(__('View invitation'), route('collaborator-invitations.show', $this->invitation->id))
            ->line(__('You can accept or decline from the invitation page.'));
    }

    /**
     * Plain values only: the invitation row is deleted once it is answered.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'invitation_id' => $this->invitation->id,
            'subject_name' => $this->subjectName(),
            'subject_url' => $this->invitation->authorable->getTrackingUrl(),
            'inviter_name' => $this->inviterName(),
            'permissions' => $this->permissionLabels(),
        ];
    }

    private function subjectName(): string
    {
        return (string) $this->invitation->authorable->name;
    }

    private function inviterName(): string
    {
        return $this->invitation->invitedBy->name ?? __('Someone');
    }

    /**
     * @return list<string>
     */
    private function permissionLabels(): array
    {
        return $this->invitation->permissions
            ->map(fn (CollaboratorPermission $permission): string => $permission->label())
            ->values()
            ->all();
    }
}
