<?php

declare(strict_types=1);

use App\Jobs\ProcessChatMessageNotification;
use App\Models\User;
use App\Notifications\NewChatMessageNotification;
use App\Services\ModeratorChatService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Notification::fake();
    Queue::fake();
});

it('Moderator chat emails follow the moderation email setting', function (): void {
    $staff = User::factory()->moderator()->create();
    $subscribed = User::factory()->create([
        'email_chat_notifications_enabled' => false,
        'email_moderation_notifications_enabled' => true,
    ]);
    $optedOut = User::factory()->create([
        'email_chat_notifications_enabled' => true,
        'email_moderation_notifications_enabled' => false,
    ]);
    $service = resolve(ModeratorChatService::class);

    foreach ([$subscribed, $optedOut] as $user) {
        new ProcessChatMessageNotification($service->postStaffReply($service->openChatFor($user), $staff, 'About your mod.'))->handle();
    }

    Notification::assertSentTo($subscribed, NewChatMessageNotification::class);
    Notification::assertNotSentTo($optedOut, NewChatMessageNotification::class);
});

it('Moderator chats ignore the per-chat mute', function (): void {
    $staff = User::factory()->moderator()->create();
    $user = User::factory()->create(['email_moderation_notifications_enabled' => true]);
    $service = resolve(ModeratorChatService::class);
    $chat = $service->openChatFor($user);
    $chat->subscriptions()->create(['user_id' => $user->id, 'notifications_enabled' => false]);

    new ProcessChatMessageNotification($service->postStaffReply($chat, $staff, 'About your mod.'))->handle();

    Notification::assertSentTo($user, NewChatMessageNotification::class);
});

it('a user reply never emails the hidden user', function (): void {
    $staff = User::factory()->moderator()->create();
    $user = User::factory()->create();
    $service = resolve(ModeratorChatService::class);
    $chat = $service->openChatFor($user);
    $service->postStaffReply($chat, $staff, 'About your mod.');

    $reply = $chat->messages()->create(['user_id' => $user->id, 'content' => 'What is wrong with it?']);

    new ProcessChatMessageNotification($reply)->handle();

    Notification::assertNothingSent();
});
