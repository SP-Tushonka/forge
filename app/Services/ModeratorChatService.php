<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Trackable;
use App\Events\ConversationUpdated;
use App\Events\MessageSent;
use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\Comment;
use App\Models\Conversation;
use App\Models\ConversationSubscription;
use App\Models\Message;
use App\Models\Mod;
use App\Models\ModClaim;
use App\Models\ModList;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\TrackingEvent;
use App\Models\User;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use LogicException;
use Throwable;

final class ModeratorChatService
{
    public const int OPEN_DAYS = 7;

    /**
     * The users told about an action on the subject.
     *
     * @return Collection<int, User>
     */
    public function recipientsFor(Model $subject): Collection
    {
        $recipients = match (true) {
            $subject instanceof Mod, $subject instanceof Addon => collect([$subject->owner])->merge($subject->collaborators),
            $subject instanceof ModVersion => $this->recipientsFor($subject->mod),
            $subject instanceof ModVersionBuild => $this->recipientsFor($subject->modVersion->mod),
            $subject instanceof AddonVersion => $this->recipientsFor($subject->addon),
            $subject instanceof Comment, $subject instanceof ModClaim => collect([$subject->user]),
            $subject instanceof ModList => collect([$subject->owner]),
            $subject instanceof User => collect([$subject]),
            default => collect(),
        };

        return $recipients->filter()->unique('id')->values();
    }

    /**
     * The user's open Moderator chat, started if they have none.
     */
    public function openChatFor(User $user): Conversation
    {
        return $this->openChat($user, User::moderatorAccount());
    }

    /**
     * Post the action's entry to each recipient's Moderator chat. Posts nothing for actions without a chat title.
     * The moderation action has already committed by now, so a failure is reported instead of thrown.
     *
     * @param  Collection<int, User>|null  $recipients  Defaults to the subject's {@see recipientsFor()}.
     * @return Collection<int, Message>
     */
    public function postActionEntry(TrackingEvent $event, Model $subject, string $userMessage, ?Collection $recipients = null): Collection
    {
        try {
            return $this->buildActionEntries($event, $subject, $userMessage, $recipients);
        } catch (Throwable $throwable) {
            report($throwable);

            return collect();
        }
    }

    /**
     * Callers check isClosed() first; this refuses too, because a reply would reopen the chat.
     */
    public function postStaffReply(Conversation $conversation, User $author, string $content): Message
    {
        throw_if($conversation->isClosed(), LogicException::class, 'Cannot reply in a closed Moderator chat.');

        return $this->send($conversation, User::moderatorAccount(), [
            'content' => $content,
            'author_id' => $author->id,
        ]);
    }

    public function isSubscribed(Conversation $chat, User $staff): bool
    {
        return $chat->subscriptions()
            ->where('user_id', $staff->id)
            ->where('notifications_enabled', true)
            ->exists();
    }

    /**
     * An unsubscribe keeps its row, so a later action by the same moderator doesn't subscribe them again.
     */
    public function setSubscribed(Conversation $chat, User $staff, bool $subscribed): void
    {
        $chat->subscriptions()->updateOrCreate(['user_id' => $staff->id], ['notifications_enabled' => $subscribed]);
    }

    /**
     * Staff subscriptions to the chat, with their user loaded. Checked at read time, so anyone who has since left staff
     * drops out. A subscription's updated_at is when it was last turned on.
     *
     * @return Collection<int, ConversationSubscription>
     */
    public function subscriptionsFor(Conversation $chat): Collection
    {
        return $chat->subscriptions()
            ->where('notifications_enabled', true)
            ->with('user')
            ->get()
            ->filter(fn (ConversationSubscription $subscription): bool => $subscription->user instanceof User
                && Gate::forUser($subscription->user)->allows('moderate', $chat))
            ->values()
            ->toBase();
    }

    /**
     * @param  Collection<int, User>|null  $recipients
     * @return Collection<int, Message>
     *
     * @throws InvalidArgumentException For a subject it can't name, before anything is written.
     */
    private function buildActionEntries(TrackingEvent $event, Model $subject, string $userMessage, ?Collection $recipients): Collection
    {
        $title = $event->getEventType()?->moderatorChatTitle();

        if ($title === null) {
            return collect();
        }

        $recipients ??= $this->recipientsFor($subject);

        if ($recipients->isEmpty()) {
            return collect();
        }

        $header = $subject instanceof User
            ? sprintf('**%s**', $title)
            : sprintf('**%s:** %s', $title, addcslashes($this->itemName($subject), '\\`*_~[]()<>#'));
        $moderator = User::moderatorAccount();
        $author = $event->visitor_id !== null ? User::query()->find($event->visitor_id) : null;

        // Recipients are only ever read by id: callers may pass users loaded with just that column, and strict mode
        // throws on any other attribute.
        return $recipients
            ->reject(fn (User $recipient): bool => $recipient->id === $moderator->id)
            ->values()
            ->map(function (User $recipient) use ($moderator, $author, $header, $userMessage, $event): Message {
                $chat = $this->openChat($recipient, $moderator);
                $message = $this->send($chat, $moderator, [
                    'content' => $header."\n\n".$userMessage,
                    'author_id' => $event->visitor_id,
                    'tracking_event_id' => $event->id,
                ]);
                $this->autoSubscribe($chat, $author);

                return $message;
            });
    }

    /**
     * Leaves an existing row alone, so a moderator who unsubscribed stays unsubscribed.
     */
    private function autoSubscribe(Conversation $chat, ?User $author): void
    {
        if (! $author instanceof User || Gate::forUser($author)->denies('moderate', $chat)) {
            return;
        }

        $chat->subscriptions()->firstOrCreate(['user_id' => $author->id], ['notifications_enabled' => true]);
    }

    /**
     * Only the newest chat can be open, because a new one starts only once every older one has closed.
     */
    private function openChat(User $user, User $moderator): Conversation
    {
        $latest = Conversation::query()
            ->moderatorChats()
            ->forUser($user)
            ->latest('moderator_chat_number')
            ->first();

        if ($latest instanceof Conversation && ! $latest->isClosed()) {
            return $latest;
        }

        // A parallel action that takes the same number first wins, and its chat is returned instead.
        return Conversation::query()->createOrFirst([
            'user1_id' => min($user->id, $moderator->id),
            'user2_id' => max($user->id, $moderator->id),
            'moderator_chat_number' => ($latest->moderator_chat_number ?? 0) + 1,
        ], [
            'created_by' => $moderator->id,
        ]);
    }

    /**
     * Message::created updates the chat and queues the email digest; the realtime events are left to the sender.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function send(Conversation $conversation, User $moderator, array $attributes): Message
    {
        $message = $conversation->messages()->create([...$attributes, 'user_id' => $moderator->id]);
        $conversation->refresh();

        $this->broadcastSafely(new MessageSent($message, $moderator));
        $this->broadcastSafely(new ConversationUpdated($conversation));

        return $message;
    }

    private function itemName(Model $subject): string
    {
        return match (true) {
            $subject instanceof Trackable => $subject->getTrackingTitle(),
            $subject instanceof ModClaim => $subject->mod->getTrackingTitle(),
            $subject instanceof ModList => $subject->title,
            $subject instanceof AddonVersion => sprintf('%s v%s', $subject->addon->name, $subject->version),
            default => throw new InvalidArgumentException(sprintf('No Moderator chat item name for %s.', $subject::class)),
        };
    }

    /**
     * Broadcast an event without letting a websocket outage fail the moderation action that triggered it.
     */
    private function broadcastSafely(ShouldBroadcast $event): void
    {
        try {
            broadcast($event)->toOthers();
        } catch (BroadcastException $broadcastException) {
            Log::warning('Moderator chat broadcast failed; realtime update skipped.', [
                'event' => $event::class,
                'exception' => $broadcastException->getMessage(),
            ]);
        }
    }
}
