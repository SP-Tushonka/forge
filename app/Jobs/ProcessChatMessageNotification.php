<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\NotificationType;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\NotificationLog;
use App\Models\User;
use App\Notifications\NewChatMessageNotification;
use App\Notifications\StaffModeratorChatReplyNotification;
use App\Services\ModeratorChatService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Timeout(60)]
#[Backoff([1, 5, 10])]
#[Tries(3)]
#[DeleteWhenMissingModels]
final class ProcessChatMessageNotification implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public Message $message
    ) {
        // Delay job by 5 minutes to allow for message deletion/editing
        $this->delay(now()->addMinutes(5));
    }

    /**
     * Execute the job.
     *
     * @throws Throwable
     */
    public function handle(): void
    {
        // Reload the message to check if it still exists
        $freshMessage = Message::query()->find($this->message->id);

        if (! $freshMessage) {
            return;
        }

        $conversation = $freshMessage->conversation;
        $sender = $freshMessage->user;

        // Get the recipient of the message (the other user in the conversation)
        $recipient = $conversation->getOtherUser($sender);

        if ($recipient?->isModeratorAccount()) {
            if ($conversation->isModeratorChat()) {
                $this->notifyModeratorChatSubscribers($conversation, $sender);
            }

            return;
        }

        if (! $recipient) {
            return;
        }

        // Don't notify when the recipient and the sender block each other
        if ($recipient->isBlockedMutually($sender)) {
            return;
        }

        // Moderator chats can't be muted, and follow the moderation email setting instead of the chat one
        if ($conversation->isModeratorChat()) {
            if (! $recipient->email_moderation_notifications_enabled) {
                return;
            }
        } elseif (! $recipient->email_chat_notifications_enabled || ! $conversation->isNotificationEnabledForUser($recipient)) {
            return;
        }

        // Get all unread messages in this conversation for the recipient
        // that were sent after the last notification was sent
        $lastNotifiedAt = $this->lastNotifiedAt($recipient, $conversation, NewChatMessageNotification::class);

        $unreadMessagesQuery = Message::query()
            ->where('conversation_id', $conversation->id)
            ->where('user_id', '!=', $recipient->id)
            ->unreadBy($recipient)
            ->orderBy('created_at', 'asc');

        if ($lastNotifiedAt instanceof CarbonImmutable) {
            $unreadMessagesQuery->where('created_at', '>', $lastNotifiedAt);
        }

        $unreadMessages = $unreadMessagesQuery->get();

        if ($unreadMessages->isEmpty() || $this->notifiedRecently($lastNotifiedAt)) {
            return;
        }

        $this->recordNotification($recipient, $conversation, NewChatMessageNotification::class);

        $recipient->notify(new NewChatMessageNotification($conversation, $unreadMessages));
    }

    /**
     * Handle a job failure.
     */
    public function failed(?Throwable $exception): void
    {
        Log::error('ProcessChatMessageNotification job failed', [
            'message_id' => $this->message->id,
            'error' => $exception?->getMessage(),
        ]);
    }

    /**
     * Read state is ignored: a colleague having opened the chat doesn't stop the email. A subscriber's own typed reply
     * does, for the messages before it, and messages from before they subscribed are never theirs to hear about.
     */
    private function notifyModeratorChatSubscribers(Conversation $chat, User $chatUser): void
    {
        foreach (resolve(ModeratorChatService::class)->subscriptionsFor($chat) as $subscription) {
            $staff = $subscription->user;

            if (! $staff->email_moderation_notifications_enabled) {
                continue;
            }

            $answeredId = Message::query()
                ->where('conversation_id', $chat->id)
                ->where('author_id', $staff->id)
                ->whereNull('tracking_event_id')
                ->max('id');
            $lastNotifiedAt = $this->lastNotifiedAt($staff, $chat, StaffModeratorChatReplyNotification::class);

            $messagesQuery = Message::query()
                ->where('conversation_id', $chat->id)
                ->where('user_id', $chatUser->id)
                ->where('created_at', '>=', $subscription->updated_at)
                ->orderBy('id');

            if ($answeredId !== null) {
                $messagesQuery->where('id', '>', $answeredId);
            }

            if ($lastNotifiedAt instanceof CarbonImmutable) {
                $messagesQuery->where('created_at', '>', $lastNotifiedAt);
            }

            $messages = $messagesQuery->get();
            if ($messages->isEmpty()) {
                continue;
            }

            if ($this->notifiedRecently($lastNotifiedAt)) {
                continue;
            }

            $this->recordNotification($staff, $chat, StaffModeratorChatReplyNotification::class);

            $staff->notify(new StaffModeratorChatReplyNotification($chat, $messages));
        }
    }

    /**
     * @param  class-string  $notificationClass
     */
    private function lastNotifiedAt(User $recipient, Conversation $conversation, string $notificationClass): ?CarbonImmutable
    {
        return NotificationLog::query()
            ->where('user_id', $recipient->id)
            ->where('notification_class', $notificationClass)
            ->where('notifiable_type', Conversation::class)
            ->where('notifiable_id', $conversation->id)
            ->latest('updated_at')
            ->first()
            ?->updated_at;
    }

    private function notifiedRecently(?CarbonImmutable $lastNotifiedAt): bool
    {
        return $lastNotifiedAt?->gt(now()->subMinutes(5)) ?? false;
    }

    /**
     * @param  class-string  $notificationClass
     */
    private function recordNotification(User $recipient, Conversation $conversation, string $notificationClass): void
    {
        DB::transaction(function () use ($recipient, $conversation, $notificationClass): void {
            NotificationLog::query()->updateOrCreate([
                'notifiable_type' => Conversation::class,
                'notifiable_id' => $conversation->id,
                'user_id' => $recipient->id,
                'notification_class' => $notificationClass,
            ], [
                'notification_type' => NotificationType::ALL,
                'updated_at' => now(),
            ]);
        });
    }
}
