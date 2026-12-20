<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Message;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

final class MessagePolicy
{
    /**
     * Reacting follows the right to send: a participant, with neither side blocking the other.
     */
    public function react(User $user, Message $message): bool
    {
        if (! $user->hasVerifiedEmail() || $message->user_id === $user->id) {
            return false;
        }

        return Gate::forUser($user)->allows('sendMessage', $message->conversation);
    }
}
