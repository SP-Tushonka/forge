<?php

declare(strict_types=1);

use App\Enums\TrackingEventType;
use App\Models\Conversation;
use App\Models\Mod;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Notifications\NewChatMessageNotification;
use App\Services\ModeratorChatService;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

function userModeratorChat(): array
{
    $staff = User::factory()->moderator()->create(['name' => 'Zelda Staffer']);
    $mod = Mod::factory()->create(['name' => 'Foo']);
    $event = TrackingEvent::query()->create([
        'event_name' => TrackingEventType::MOD_DISABLE->value,
        'visitable_type' => $mod->getMorphClass(),
        'visitable_id' => $mod->getKey(),
        'visitor_type' => $staff->getMorphClass(),
        'visitor_id' => $staff->id,
        'is_moderation_action' => true,
        'reason' => 'Internal note',
    ]);

    resolve(ModeratorChatService::class)->postActionEntry($event, $mod, 'Please fix the readme.');

    return [$mod->owner, $staff, Conversation::query()->moderatorChats()->sole()];
}

function closeModeratorChat(Conversation $conversation): void
{
    $conversation->update(['last_message_at' => now()->subDays(7)]);
}

it('the user sees Moderator and never the staff author', function (): void {
    [$user, $staff, $chat] = userModeratorChat();

    Livewire::actingAs($user)
        ->test('pages::chat', ['conversationHash' => $chat->hash_id])
        ->assertSee('Moderator')
        ->assertSee('Please fix the readme.')
        ->assertDontSee($staff->name)
        ->assertDontSeeHtml('author_id');
});

it('the user can reply in an open Moderator chat', function (): void {
    [$user, , $chat] = userModeratorChat();

    Livewire::actingAs($user)
        ->test('pages::chat', ['conversationHash' => $chat->hash_id])
        ->set('messageText', 'Fixed it.')
        ->call('sendMessage');

    expect($chat->messages()->where('content', 'Fixed it.')->sole()->user_id)->toBe($user->id);
});

it('the user cannot reply in a closed chat', function (): void {
    [$user, , $chat] = userModeratorChat();
    closeModeratorChat($chat);
    $before = $chat->messages()->count();

    Livewire::actingAs($user)
        ->test('pages::chat', ['conversationHash' => $chat->hash_id])
        ->assertSee('This chat is closed.')
        ->set('messageText', 'Too late.')
        ->call('sendMessage')
        ->assertForbidden();

    expect($chat->messages()->count())->toBe($before);
});

it('Moderator chats cannot be muted', function (): void {
    [$user, , $chat] = userModeratorChat();

    $component = Livewire::actingAs($user)
        ->test('pages::chat', ['conversationHash' => $chat->hash_id])
        ->assertDontSee('Disable Notifications')
        ->call('toggleNotifications');

    expect($chat->isNotificationEnabledForUser($user))->toBeTrue()
        ->and($component->instance()->isNotificationEnabled())->toBeTrue();
});

it('no profile link, block option or online status for Moderator', function (): void {
    [$user, , $chat] = userModeratorChat();
    $moderator = User::moderatorAccount();

    Livewire::actingAs($user)
        ->test('pages::chat', ['conversationHash' => $chat->hash_id])
        ->set('onlineUsers', [$moderator->id => true])
        ->assertDontSeeHtml($moderator->profile_url)
        ->assertDontSeeHtml('chat-header-profile-link')
        ->assertDontSeeHtml('openBlockModal')
        ->assertDontSee('Online')
        ->assertDontSee('Offline')
        ->assertDontSee('Last seen')
        ->assertDontSeeHtml('bg-green-400');
});

it('the chat email has no unsubscribe link for Moderator chats', function (): void {
    [$user, , $chat] = userModeratorChat();

    $mail = new NewChatMessageNotification($chat, $chat->messages()->get())->toMail($user);

    expect($mail->footerLines)->toBeEmpty();
});

it('the unsubscribe route leaves Moderator chats unmuted', function (): void {
    [$user, , $chat] = userModeratorChat();

    $url = URL::signedRoute('chat.unsubscribe', ['user' => $user->id, 'conversation' => $chat->hash_id]);

    $this->get($url)->assertRedirect();

    expect($chat->subscriptions()->where('user_id', $user->id)->exists())->toBeFalse()
        ->and($chat->isNotificationEnabledForUser($user))->toBeTrue();
});

it('the nav dropdown shows Moderator without an online dot', function (): void {
    [$user, $staff] = userModeratorChat();
    $moderator = User::moderatorAccount();

    Livewire::actingAs($user)
        ->test('navigation-chat')
        ->set('onlineUsers', [$moderator->id => true])
        ->assertSee('Moderator')
        ->assertDontSee($staff->name)
        ->assertDontSeeHtml('author_id')
        ->assertDontSeeHtml('bg-green-400');
});

it('only closed Moderator chats are marked Closed in the chat list', function (): void {
    [$user, $staff, $closed] = userModeratorChat();
    closeModeratorChat($closed);

    $mod = Mod::factory()->create(['owner_id' => $user->id]);
    $event = TrackingEvent::query()->create([
        'event_name' => TrackingEventType::MOD_DISABLE->value,
        'visitable_type' => $mod->getMorphClass(),
        'visitable_id' => $mod->getKey(),
        'visitor_type' => $staff->getMorphClass(),
        'visitor_id' => $staff->id,
        'is_moderation_action' => true,
        'reason' => 'Internal note',
    ]);
    resolve(ModeratorChatService::class)->postActionEntry($event, $mod, 'Another note.');

    $open = Conversation::query()->moderatorChats()->whereKeyNot($closed->id)->sole();

    $html = Livewire::actingAs($user)->test('pages::chat', ['conversationHash' => $open->hash_id])->html();

    expect(mb_substr_count($html, 'Closed'))->toBe(1);
});
