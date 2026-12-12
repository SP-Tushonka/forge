<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Notifications\Messages\NotificationMailMessage;
use App\Traits\ThrottlesOutboundEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Tells a staff member subscribed to a Moderator chat that its user replied.
 */
final class StaffModeratorChatReplyNotification extends Notification implements ShouldQueue
{
    use Queueable;
    use ThrottlesOutboundEmail;

    /**
     * @param  Collection<int, Message>  $messages  The user's new messages, oldest first.
     */
    public function __construct(
        public Conversation $conversation,
        public Collection $messages,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): NotificationMailMessage
    {
        $name = $this->conversation->moderatorChatUser()?->name ?? 'A user';
        $subject = sprintf('%s replied in their Moderator chat', $name);

        $mailMessage = (new NotificationMailMessage)
            ->subject($subject)
            ->greeting($subject);

        foreach ($this->messages->take(3) as $message) {
            $mailMessage->line('> '.Str::limit($message->content, 200));
        }

        $extra = $this->messages->count() - 3;

        if ($extra > 0) {
            $mailMessage->line(sprintf('*...and %d more %s*', $extra, $extra === 1 ? 'message' : 'messages'));
        }

        $unsubscribeUrl = URL::signedRoute('chat.unsubscribe', [
            'user' => $notifiable->id,
            'conversation' => $this->conversation->hash_id,
        ]);

        return $mailMessage
            ->action('View Chat', route('moderator-chat', ['conversationHash' => $this->conversation->hash_id]))
            ->footer(sprintf('You get these emails because you are subscribed to this Moderator chat. [Unsubscribe](%s)', $unsubscribeUrl));
    }

    /**
     * @return array<int, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [];
    }
}
