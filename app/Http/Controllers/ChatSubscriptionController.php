<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\User;
use App\Services\ModeratorChatService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

final class ChatSubscriptionController extends Controller
{
    /**
     * Handle the unsubscribe request for chat notifications.
     */
    public function unsubscribe(User $user, string $conversationHashId): RedirectResponse
    {
        // Find the conversation by hash ID
        $conversation = Conversation::findByHashId($conversationHashId);

        if (! $conversation instanceof Conversation) {
            return to_route('home')
                ->with('error', 'Conversation not found.');
        }

        if ($conversation->isModeratorChat() && Gate::forUser($user)->allows('moderate', $conversation)) {
            resolve(ModeratorChatService::class)->setSubscribed($conversation, $user, false);

            return to_route('moderator-chat', ['conversationHash' => $conversation->hash_id])
                ->with('success', 'You will no longer get emails about this Moderator chat.');
        }

        // Verify the user is part of this conversation
        if (! $conversation->hasUser($user)) {
            return to_route('home')
                ->with('error', 'You are not a participant in this conversation.');
        }

        if ($conversation->isModeratorChat()) {
            return to_route('chat', $conversation->hash_id)
                ->with('error', 'Moderator chats cannot be muted.');
        }

        // Disable notifications for this specific conversation
        $conversation->subscriptions()->updateOrCreate(
            ['user_id' => $user->id],
            ['notifications_enabled' => false]
        );

        return to_route('chat', $conversation->hash_id)
            ->with('success', 'You have been unsubscribed from notifications for this conversation.');
    }
}
