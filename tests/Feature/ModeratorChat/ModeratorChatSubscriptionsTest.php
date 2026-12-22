<?php

declare(strict_types=1);

use App\Enums\TrackingEventType;
use App\Jobs\ProcessChatMessageNotification;
use App\Models\Conversation;
use App\Models\Mod;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Notifications\StaffModeratorChatReplyNotification;
use App\Services\ModeratorChatService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;

beforeEach(function (): void {
    Notification::fake();
    Queue::fake();
});

/**
 * Posts a disable entry for the mod and returns its owner's chat. A null actor leaves the event without a visitor.
 */
function subscriptionChat(Mod $mod, ?User $actor): Conversation
{
    $event = TrackingEvent::query()->create([
        'event_name' => TrackingEventType::MOD_DISABLE->value,
        'visitable_type' => $mod->getMorphClass(),
        'visitable_id' => $mod->getKey(),
        'visitor_type' => $actor?->getMorphClass(),
        'visitor_id' => $actor?->id,
        'is_moderation_action' => true,
        'reason' => 'Internal note',
    ]);
    $service = resolve(ModeratorChatService::class);
    $service->postActionEntry($event, $mod, 'Please fix the readme.');

    return $service->openChatFor($mod->owner);
}

it('the moderator whose action starts a chat is subscribed', function (): void {
    $actor = User::factory()->moderator()->create();
    $chat = subscriptionChat(Mod::factory()->create(), $actor);

    expect(resolve(ModeratorChatService::class)->isSubscribed($chat, $actor))->toBeTrue();
});

it('a moderator whose action joins an open chat is subscribed too', function (): void {
    $first = User::factory()->moderator()->create();
    $second = User::factory()->moderator()->create();
    $mod = Mod::factory()->create();
    subscriptionChat($mod, $first);
    $chat = subscriptionChat($mod, $second);

    expect(Conversation::query()->moderatorChats()->count())->toBe(1)
        ->and(resolve(ModeratorChatService::class)->subscriptionsFor($chat)->pluck('user_id')->sort()->values()->all())
        ->toBe(collect([$first->id, $second->id])->sort()->values()->all());
});

it('an action subscribes its author to every recipient chat but never their own', function (): void {
    $actor = User::factory()->moderator()->create();
    $collaborator = User::factory()->create();
    $mod = Mod::factory()->create();
    $mod->addCollaborator($actor);
    $mod->addCollaborator($collaborator);
    subscriptionChat($mod, $actor);
    $service = resolve(ModeratorChatService::class);

    $subscribedChatUserIds = Conversation::query()->moderatorChats()->get()
        ->filter(fn (Conversation $chat): bool => $service->isSubscribed($chat, $actor))
        ->map(fn (Conversation $chat): ?int => $chat->moderatorChatUser()?->id)
        ->sort()->values()->all();

    expect(Conversation::query()->moderatorChats()->count())->toBe(3)
        ->and($subscribedChatUserIds)->toBe(collect([$mod->owner_id, $collaborator->id])->sort()->values()->all())
        ->and($service->openChatFor($actor)->subscriptions()->count())->toBe(0);
});

it('unsubscribing sticks when the same moderator acts again', function (): void {
    $actor = User::factory()->moderator()->create();
    $mod = Mod::factory()->create();
    $service = resolve(ModeratorChatService::class);
    $chat = subscriptionChat($mod, $actor);
    $service->setSubscribed($chat, $actor, false);

    subscriptionChat($mod, $actor);

    expect($service->isSubscribed($chat, $actor))->toBeFalse();
});

it('a hand-typed reply does not subscribe', function (): void {
    $staff = User::factory()->moderator()->create();
    $chat = subscriptionChat(Mod::factory()->create(), User::factory()->moderator()->create());

    resolve(ModeratorChatService::class)->postStaffReply($chat, $staff, 'We are on it.');

    expect(resolve(ModeratorChatService::class)->isSubscribed($chat, $staff))->toBeFalse();
});

it('an action without an author subscribes nobody', function (): void {
    $chat = subscriptionChat(Mod::factory()->create(), null);

    expect($chat->subscriptions()->count())->toBe(0);
});

it('only staff rows count as subscribers', function (): void {
    $actor = User::factory()->moderator()->create();
    $mod = Mod::factory()->create();
    $service = resolve(ModeratorChatService::class);
    $chat = subscriptionChat($mod, $actor);
    $chat->subscriptions()->create(['user_id' => $mod->owner_id, 'notifications_enabled' => true]);
    $demoted = User::factory()->moderator()->create();
    $service->setSubscribed($chat, $demoted, true);
    $demoted->forceFill(['user_role_id' => null])->save();
    $deleted = User::factory()->moderator()->create();
    $service->setSubscribed($chat, $deleted, true);
    $deleted->delete();

    expect($service->subscriptionsFor($chat)->pluck('user_id')->all())->toBe([$actor->id]);
});

it('subscribers are emailed when the user replies, even after a colleague read it', function (): void {
    $actor = User::factory()->moderator()->create();
    $follower = User::factory()->moderator()->create();
    $mod = Mod::factory()->create();
    $chat = subscriptionChat($mod, $actor);
    resolve(ModeratorChatService::class)->setSubscribed($chat, $follower, true);
    $reply = $chat->messages()->create(['user_id' => $mod->owner_id, 'content' => 'Why was it disabled?']);
    $chat->markReadBy(User::moderatorAccount());

    new ProcessChatMessageNotification($reply)->handle();

    Notification::assertSentTo([$actor, $follower], StaffModeratorChatReplyNotification::class,
        fn (StaffModeratorChatReplyNotification $notification): bool => $notification->messages->pluck('id')->all() === [$reply->id]);
    Notification::assertNotSentTo($mod->owner, StaffModeratorChatReplyNotification::class);
});

it('a new subscriber is emailed only about replies after they subscribed', function (): void {
    $follower = User::factory()->moderator()->create();
    $mod = Mod::factory()->create();
    $chat = subscriptionChat($mod, User::factory()->moderator()->create());
    $chat->messages()->create(['user_id' => $mod->owner_id, 'content' => 'Old question.']);
    $this->travel(1)->hours();
    resolve(ModeratorChatService::class)->setSubscribed($chat, $follower, true);
    $this->travel(1)->minutes();
    $reply = $chat->messages()->create(['user_id' => $mod->owner_id, 'content' => 'New question.']);

    new ProcessChatMessageNotification($reply)->handle();

    Notification::assertSentTo($follower, StaffModeratorChatReplyNotification::class,
        fn (StaffModeratorChatReplyNotification $notification): bool => $notification->messages->pluck('id')->all() === [$reply->id]);
});

it('unsubscribed staff and staff with moderation emails off are not emailed', function (): void {
    $actor = User::factory()->moderator()->create(['email_moderation_notifications_enabled' => false]);
    $leaver = User::factory()->moderator()->create();
    $mod = Mod::factory()->create();
    $chat = subscriptionChat($mod, $actor);
    resolve(ModeratorChatService::class)->setSubscribed($chat, $leaver, false);
    $reply = $chat->messages()->create(['user_id' => $mod->owner_id, 'content' => 'Why?']);

    new ProcessChatMessageNotification($reply)->handle();

    Notification::assertNothingSent();
});

it('a subscriber who answered is emailed only about newer messages', function (): void {
    $actor = User::factory()->moderator()->create();
    $mod = Mod::factory()->create();
    $chat = subscriptionChat($mod, $actor);
    $first = $chat->messages()->create(['user_id' => $mod->owner_id, 'content' => 'Why?']);
    $this->travel(1)->minutes();
    resolve(ModeratorChatService::class)->postStaffReply($chat, $actor, 'Because of the readme.');

    new ProcessChatMessageNotification($first)->handle();

    Notification::assertNothingSent();

    $this->travel(1)->minutes();
    $second = $chat->messages()->create(['user_id' => $mod->owner_id, 'content' => 'Fixed it.']);

    new ProcessChatMessageNotification($second)->handle();

    Notification::assertSentTo($actor, StaffModeratorChatReplyNotification::class,
        fn (StaffModeratorChatReplyNotification $notification): bool => $notification->messages->pluck('id')->all() === [$second->id]);
});

it("a subscriber's later action entry does not count as answering", function (): void {
    $actor = User::factory()->moderator()->create();
    $mod = Mod::factory()->create();
    $chat = subscriptionChat($mod, $actor);
    $reply = $chat->messages()->create(['user_id' => $mod->owner_id, 'content' => 'Why?']);
    $this->travel(1)->minutes();
    subscriptionChat($mod, $actor);

    new ProcessChatMessageNotification($reply)->handle();

    Notification::assertSentTo($actor, StaffModeratorChatReplyNotification::class);
});

it('a subscriber gets at most one email every 5 minutes per chat', function (): void {
    $actor = User::factory()->moderator()->create();
    $mod = Mod::factory()->create();
    $chat = subscriptionChat($mod, $actor);
    $send = fn (string $content) => new ProcessChatMessageNotification(
        $chat->messages()->create(['user_id' => $mod->owner_id, 'content' => $content])
    )->handle();

    $send('One.');
    $this->travel(1)->minutes();
    $send('Two.');

    Notification::assertSentToTimes($actor, StaffModeratorChatReplyNotification::class, 1);

    $this->travel(5)->minutes();
    $send('Three.');

    Notification::assertSentToTimes($actor, StaffModeratorChatReplyNotification::class, 2);
});

it('a message to the Moderator account outside a Moderator chat emails no staff', function (): void {
    $staff = User::factory()->moderator()->create();
    $user = User::factory()->create();
    $normal = Conversation::findOrCreateBetween($user, User::moderatorAccount());
    $normal->subscriptions()->create(['user_id' => $staff->id, 'notifications_enabled' => true]);
    $message = $normal->messages()->create(['user_id' => $user->id, 'content' => 'Hello?']);

    new ProcessChatMessageNotification($message)->handle();

    Notification::assertNothingSent();
});

it('the staff email links to the staff chat page and carries an unsubscribe link', function (): void {
    $actor = User::factory()->moderator()->create();
    $mod = Mod::factory()->create();
    $chat = subscriptionChat($mod, $actor);
    $reply = $chat->messages()->create(['user_id' => $mod->owner_id, 'content' => 'Why was it disabled?']);
    $notification = new StaffModeratorChatReplyNotification($chat, collect([$reply]));
    $mail = $notification->toMail($actor);
    $unsubscribeUrl = URL::signedRoute('chat.unsubscribe', ['user' => $actor->id, 'conversation' => $chat->hash_id]);

    expect($notification->via($actor))->toBe(['mail'])
        ->and($mail->subject)->toBe($mod->owner->name.' replied in their Moderator chat')
        ->and($mail->actionUrl)->toBe(route('moderator-chat', ['conversationHash' => $chat->hash_id]))
        ->and($mail->introLines)->toContain('> Why was it disabled?')
        ->and(array_any($mail->footerLines, fn (string $line): bool => str_contains($line, $unsubscribeUrl)))->toBeTrue();
});

it('the unsubscribe link unsubscribes staff and returns them to the staff chat page', function (): void {
    $actor = User::factory()->moderator()->create();
    $chat = subscriptionChat(Mod::factory()->create(), $actor);

    $this->get(URL::signedRoute('chat.unsubscribe', ['user' => $actor->id, 'conversation' => $chat->hash_id]))
        ->assertRedirect(route('moderator-chat', ['conversationHash' => $chat->hash_id]));

    expect(resolve(ModeratorChatService::class)->isSubscribed($chat, $actor))->toBeFalse()
        ->and($chat->subscriptions()->where('user_id', $actor->id)->sole()->notifications_enabled)->toBeFalse();
});
