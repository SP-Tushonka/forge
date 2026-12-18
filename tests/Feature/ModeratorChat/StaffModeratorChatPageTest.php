<?php

declare(strict_types=1);

use App\Enums\TrackingEventType;
use App\Events\ConversationUpdated;
use App\Events\MessageRead;
use App\Events\MessageSent;
use App\Events\UserStartedTyping;
use App\Events\UserStoppedTyping;
use App\Models\Conversation;
use App\Models\Mod;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Services\ModeratorChatService;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

/**
 * A Moderator chat started by an action the given staff member took on a mod the user owns.
 */
function staffPageChat(User $user, User $actor): Conversation
{
    $mod = Mod::factory()->create(['owner_id' => $user->id]);
    $event = TrackingEvent::query()->create([
        'event_name' => TrackingEventType::MOD_DISABLE->value,
        'visitable_type' => $mod->getMorphClass(),
        'visitable_id' => $mod->getKey(),
        'visitor_type' => $actor->getMorphClass(),
        'visitor_id' => $actor->id,
        'is_moderation_action' => true,
        'reason' => 'Internal note',
    ]);

    return resolve(ModeratorChatService::class)->postActionEntry($event, $mod, 'Please fix the readme.')->sole()->conversation;
}

it('regular users are forbidden', function (): void {
    $this->actingAs(User::factory()->create())
        ->get(route('moderator-chat'))
        ->assertForbidden();
});

it('staff see open chats, and waiting chats are marked', function (): void {
    $staff = User::factory()->moderator()->create();
    $actor = User::factory()->moderator()->create();
    $waitingUser = User::factory()->create(['name' => 'Waiting Wanda']);
    $answeredUser = User::factory()->create(['name' => 'Answered Arnold']);
    $closedUser = User::factory()->create(['name' => 'Closed Clara']);

    $waiting = staffPageChat($waitingUser, $actor);
    $waiting->messages()->create(['user_id' => $waitingUser->id, 'content' => 'Why was it disabled?']);
    $answered = staffPageChat($answeredUser, $actor);
    staffPageChat($closedUser, $actor)->update(['last_message_at' => now()->subDays(7)]);

    $this->actingAs($staff)
        ->get(route('moderator-chat'))
        ->assertOk()
        ->assertSee('Moderator Chats - The Forge')
        ->assertSee('Moderator Chats')
        ->assertSee('Open')
        ->assertSee('Closed')
        ->assertSee('Waiting Wanda')
        ->assertSee('Answered Arnold')
        ->assertDontSee('Closed Clara')
        ->assertSee('data-test="waiting-'.$waiting->hash_id.'"', false)
        ->assertDontSee('data-test="waiting-'.$answered->hash_id.'"', false);
});

it('the closed filter lists only closed chats', function (): void {
    $staff = User::factory()->moderator()->create();
    $actor = User::factory()->moderator()->create();
    staffPageChat(User::factory()->create(['name' => 'Open Olga']), $actor);
    staffPageChat(User::factory()->create(['name' => 'Closed Clara']), $actor)
        ->update(['last_message_at' => now()->subDays(7)]);

    Livewire::actingAs($staff)
        ->test('pages::admin.moderator-chat')
        ->set('status', 'closed')
        ->assertSee('Closed Clara')
        ->assertDontSee('Open Olga');

    Livewire::actingAs($staff)
        ->test('pages::admin.moderator-chat')
        ->assertSee('Open Olga')
        ->assertDontSee('Closed Clara');
});

it('shows the empty state when there are no chats', function (): void {
    Livewire::actingAs(User::factory()->moderator()->create())
        ->test('pages::admin.moderator-chat')
        ->assertSee('No moderator chats.');
});

it('staff messages are labelled with their author', function (): void {
    $viewer = User::factory()->moderator()->create();
    $author = User::factory()->moderator()->create(['name' => 'Alex Author']);
    $chat = staffPageChat(User::factory()->create(), $author);
    resolve(ModeratorChatService::class)->postStaffReply($chat, $author, 'We are looking into it.');

    Livewire::actingAs($viewer)
        ->test('pages::admin.moderator-chat', ['conversationHash' => $chat->hash_id])
        ->assertSee('Mod disabled:')
        ->assertSee('We are looking into it.')
        ->assertSee('Moderator (Alex Author)')
        ->assertDontSee('Moderator (former staff)');

    $author->delete();

    Livewire::actingAs($viewer)
        ->test('pages::admin.moderator-chat', ['conversationHash' => $chat->hash_id])
        ->assertSee('Moderator (former staff)')
        ->assertDontSee('Alex Author');
});

it('sending posts as Moderator with the sender as author', function (): void {
    $staff = User::factory()->moderator()->create();
    $chat = staffPageChat(User::factory()->create(), User::factory()->moderator()->create());

    Livewire::actingAs($staff)
        ->test('pages::admin.moderator-chat', ['conversationHash' => $chat->hash_id])
        ->set('messageText', '  We are on it.  ')
        ->call('send')
        ->assertHasNoErrors()
        ->assertSet('messageText', '')
        ->assertSee('We are on it.');

    $message = $chat->messages()->where('content', 'We are on it.')->sole();

    expect($message->user_id)->toBe(User::moderatorAccount()->id)
        ->and($message->author_id)->toBe($staff->id);
});

it('sending is refused in a closed chat', function (): void {
    $staff = User::factory()->moderator()->create();
    $chat = staffPageChat(User::factory()->create(), User::factory()->moderator()->create());
    $chat->update(['last_message_at' => now()->subDays(7)]);

    $before = $chat->messages()->count();

    Livewire::actingAs($staff)
        ->test('pages::admin.moderator-chat', ['conversationHash' => $chat->hash_id])
        ->assertSee('This chat is closed.')
        ->set('messageText', 'Too late.')
        ->call('send')
        ->assertOk()
        ->assertSee('This chat is closed.');

    expect($chat->messages()->count())->toBe($before)
        ->and($chat->messages()->where('content', 'Too late.')->exists())->toBeFalse();
});

it("a staff member's own chat is hidden and opening it is forbidden", function (): void {
    $staff = User::factory()->moderator()->create();
    $actor = User::factory()->moderator()->create();
    $own = staffPageChat($staff, $actor);
    $other = staffPageChat(User::factory()->create(['name' => 'Visible Vera']), $actor);

    $chatIds = Livewire::actingAs($staff)
        ->test('pages::admin.moderator-chat')
        ->assertSee('Visible Vera')
        ->get('chats')
        ->getCollection()
        ->pluck('id')
        ->all();

    expect($chatIds)->toBe([$other->id]);

    $this->actingAs($staff)
        ->get(route('moderator-chat', ['conversationHash' => $own->hash_id]))
        ->assertForbidden();
});

it('the join warning shows only to staff new to a chat that others are in', function (): void {
    $warning = 'Another moderator is already part of this chat, are you sure you want to continue typing?';
    $me = User::factory()->moderator()->create();
    $user = User::factory()->create();

    $noStaff = resolve(ModeratorChatService::class)->openChatFor($user);
    $noStaff->messages()->create(['user_id' => $user->id, 'content' => 'Hello?']);

    $onlyMe = staffPageChat(User::factory()->create(), $me);

    $othersOnly = staffPageChat(User::factory()->create(), User::factory()->moderator()->create());

    Livewire::actingAs($me)
        ->test('pages::admin.moderator-chat', ['conversationHash' => $noStaff->hash_id])
        ->assertSet('needsJoinWarning', false)
        ->assertDontSee($warning);

    Livewire::actingAs($me)
        ->test('pages::admin.moderator-chat', ['conversationHash' => $onlyMe->hash_id])
        ->assertSet('needsJoinWarning', false)
        ->assertDontSee($warning);

    Livewire::actingAs($me)
        ->test('pages::admin.moderator-chat', ['conversationHash' => $othersOnly->hash_id])
        ->assertSet('needsJoinWarning', true)
        ->assertSee($warning)
        ->assertSee('Continue')
        ->assertSee('Cancel')
        ->set('messageText', 'Joining in.')
        ->call('send')
        ->assertSet('needsJoinWarning', false)
        ->assertDontSee($warning);
});

it("opening a chat marks the user's messages read by Moderator", function (): void {
    Event::fake([MessageRead::class]);

    $staff = User::factory()->moderator()->create();
    $user = User::factory()->create();
    $chat = staffPageChat($user, User::factory()->moderator()->create());
    $reply = $chat->messages()->create(['user_id' => $user->id, 'content' => 'Why?']);
    $moderator = User::moderatorAccount();

    Livewire::actingAs($staff)
        ->test('pages::admin.moderator-chat', ['conversationHash' => $chat->hash_id]);

    expect($reply->isReadBy($moderator))->toBeTrue()
        ->and($reply->isReadBy($staff))->toBeFalse();

    Event::assertDispatched(MessageRead::class, fn (MessageRead $event): bool => $event->reader->id === $moderator->id
        && $event->conversation->id === $chat->id);
    Event::assertNotDispatched(MessageRead::class, fn (MessageRead $event): bool => $event->reader->id === $staff->id);
});

it('staff typing broadcasts as Moderator', function (): void {
    Event::fake([UserStartedTyping::class, UserStoppedTyping::class]);

    $staff = User::factory()->moderator()->create();
    $chat = staffPageChat(User::factory()->create(), User::factory()->moderator()->create());
    $moderator = User::moderatorAccount();

    Livewire::actingAs($staff)
        ->test('pages::admin.moderator-chat', ['conversationHash' => $chat->hash_id])
        ->call('startTyping')
        ->call('startTyping')
        ->call('stopTyping');

    Event::assertDispatchedTimes(UserStartedTyping::class, 1);
    Event::assertDispatched(UserStartedTyping::class, fn (UserStartedTyping $event): bool => $event->user->id === $moderator->id
        && $event->conversation->id === $chat->id);
    Event::assertDispatched(UserStoppedTyping::class, fn (UserStoppedTyping $event): bool => $event->user->id === $moderator->id);
});

it("the page links to the user's profile and Moderation History", function (): void {
    $staff = User::factory()->moderator()->create();
    $user = User::factory()->create();
    $chat = staffPageChat($user, User::factory()->moderator()->create());

    Livewire::actingAs($staff)
        ->test('pages::admin.moderator-chat', ['conversationHash' => $chat->hash_id])
        ->assertSee($user->name)
        ->assertSeeHtml($user->profile_url)
        ->assertSeeHtml(route('moderation-history', ['type' => 'user', 'id' => $user->id]));
});

it('marking a chat viewed clears Waiting for every staff member', function (): void {
    $staff = User::factory()->moderator()->create();
    $otherStaff = User::factory()->moderator()->create();
    $user = User::factory()->create();
    $chat = staffPageChat($user, User::factory()->moderator()->create());
    $reply = $chat->messages()->create(['user_id' => $user->id, 'content' => 'ok']);
    $waitingMarker = 'data-test="waiting-'.$chat->hash_id.'"';

    Livewire::actingAs($staff)
        ->test('pages::admin.moderator-chat', ['conversationHash' => $chat->hash_id])
        ->assertSee('Mark as viewed')
        ->assertSeeHtml($waitingMarker)
        ->call('markViewed', $reply->id)
        ->assertDispatched('moderator-chat-waiting-changed')
        ->assertNotDispatched('toast-show')
        ->assertDontSee('Mark as viewed')
        ->assertDontSeeHtml($waitingMarker);

    expect($chat->fresh()->waiting_dismissed_message_id)->toBe($reply->id);

    Livewire::actingAs($otherStaff)
        ->test('pages::admin.moderator-chat')
        ->assertSee($user->name)
        ->assertDontSeeHtml($waitingMarker);

    expect(Livewire::actingAs($otherStaff)->test('navigation-moderator-chat')->get('waitingCount'))->toBe(0);
});

it('Mark as viewed shows only while a chat is waiting', function (): void {
    $staff = User::factory()->moderator()->create();
    $actor = User::factory()->moderator()->create();
    $answered = staffPageChat(User::factory()->create(), $actor);
    $closedUser = User::factory()->create();
    $closed = staffPageChat($closedUser, $actor);
    $closed->messages()->create(['user_id' => $closedUser->id, 'content' => 'ok']);
    $closed->update(['last_message_at' => now()->subDays(7)]);

    Livewire::actingAs($staff)
        ->test('pages::admin.moderator-chat', ['conversationHash' => $answered->hash_id])
        ->assertDontSee('Mark as viewed');

    Livewire::actingAs($staff)
        ->test('pages::admin.moderator-chat', ['conversationHash' => $closed->hash_id])
        ->assertDontSee('Mark as viewed');
});

it('a stale Mark as viewed dismisses nothing', function (): void {
    $staff = User::factory()->moderator()->create();
    $user = User::factory()->create();
    $chat = staffPageChat($user, User::factory()->moderator()->create());
    $first = $chat->messages()->create(['user_id' => $user->id, 'content' => 'ok']);
    $chat->messages()->create(['user_id' => $user->id, 'content' => 'Wait, one more thing.']);

    Livewire::actingAs($staff)
        ->test('pages::admin.moderator-chat', ['conversationHash' => $chat->hash_id])
        ->call('markViewed', $first->id)
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => str_contains((string) ($params['slots']['text'] ?? ''), 'A new message arrived'))
        ->assertNotDispatched('moderator-chat-waiting-changed')
        ->assertSee('Mark as viewed')
        ->assertSeeHtml('data-test="waiting-'.$chat->hash_id.'"');

    expect($chat->fresh()->waiting_dismissed_message_id)->toBeNull();
});

it('a closed chat cannot be marked viewed', function (): void {
    $staff = User::factory()->moderator()->create();
    $user = User::factory()->create();
    $chat = staffPageChat($user, User::factory()->moderator()->create());
    $reply = $chat->messages()->create(['user_id' => $user->id, 'content' => 'ok']);
    $chat->update(['last_message_at' => now()->subDays(7)]);

    Livewire::actingAs($staff)
        ->test('pages::admin.moderator-chat', ['conversationHash' => $chat->hash_id])
        ->call('markViewed', $reply->id);

    expect($chat->fresh()->waiting_dismissed_message_id)->toBeNull();
});

it('marking viewed sends nothing to the user', function (): void {
    $staff = User::factory()->moderator()->create();
    $user = User::factory()->create();
    $chat = staffPageChat($user, User::factory()->moderator()->create());
    $reply = $chat->messages()->create(['user_id' => $user->id, 'content' => 'ok']);
    $lastMessageAt = $chat->fresh()->last_message_at;
    $messageCount = $chat->messages()->count();

    $component = Livewire::actingAs($staff)
        ->test('pages::admin.moderator-chat', ['conversationHash' => $chat->hash_id]);

    // Opening the chat sends a read receipt, so fake only once it is open.
    Event::fake([MessageSent::class, MessageRead::class, ConversationUpdated::class, UserStartedTyping::class, UserStoppedTyping::class]);

    $component->call('markViewed', $reply->id);

    Event::assertNothingDispatched();
    expect($chat->messages()->count())->toBe($messageCount)
        ->and($chat->fresh()->last_message_at->equalTo($lastMessageAt))->toBeTrue();
});

it('the subscribe button toggles the subscription', function (): void {
    $staff = User::factory()->moderator()->create();
    $chat = staffPageChat(User::factory()->create(), User::factory()->moderator()->create());
    $service = resolve(ModeratorChatService::class);

    $component = Livewire::actingAs($staff)
        ->test('pages::admin.moderator-chat', ['conversationHash' => $chat->hash_id])
        ->assertSeeHtml('data-test="subscribe-button"')
        ->call('toggleSubscription')
        ->assertDispatched('toast-show')
        ->assertSee('Unsubscribe');

    expect($service->isSubscribed($chat, $staff))->toBeTrue();

    $component->call('toggleSubscription');

    expect($service->isSubscribed($chat, $staff))->toBeFalse();
});

it('a closed chat has no subscribe button and refuses the toggle', function (): void {
    $staff = User::factory()->moderator()->create();
    $chat = staffPageChat(User::factory()->create(), User::factory()->moderator()->create());
    $chat->update(['last_message_at' => now()->subDays(7)]);

    Livewire::actingAs($staff)
        ->test('pages::admin.moderator-chat', ['conversationHash' => $chat->hash_id])
        ->assertDontSeeHtml('data-test="subscribe-button"')
        ->call('toggleSubscription');

    expect(resolve(ModeratorChatService::class)->isSubscribed($chat, $staff))->toBeFalse();
});

it('the subscribe button warns staff whose moderation emails are off', function (): void {
    $warning = 'Your moderation emails are turned off';
    $chat = staffPageChat(User::factory()->create(), User::factory()->moderator()->create());

    Livewire::actingAs(User::factory()->moderator()->create(['email_moderation_notifications_enabled' => false]))
        ->test('pages::admin.moderator-chat', ['conversationHash' => $chat->hash_id])
        ->assertSee($warning);

    Livewire::actingAs(User::factory()->moderator()->create(['email_moderation_notifications_enabled' => true]))
        ->test('pages::admin.moderator-chat', ['conversationHash' => $chat->hash_id])
        ->assertDontSee($warning);
});

it('rendering the page as staff does not create the Moderator user', function (): void {
    Livewire::actingAs(User::factory()->moderator()->create())
        ->test('pages::admin.moderator-chat')
        ->assertSee('No moderator chats.');

    expect(User::query()->withoutGlobalScopes()->whereNotNull('system_key')->count())->toBe(0);
});
