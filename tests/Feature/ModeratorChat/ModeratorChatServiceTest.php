<?php

declare(strict_types=1);

use App\Enums\TrackingEventType;
use App\Events\ConversationUpdated;
use App\Events\MessageSent;
use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\Conversation;
use App\Models\License;
use App\Models\Message;
use App\Models\Mod;
use App\Models\ModClaim;
use App\Models\ModList;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Services\ModeratorChatService;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

function moderatorChatEvent(TrackingEventType $type, Model $subject, User $staff): TrackingEvent
{
    return TrackingEvent::query()->create([
        'event_name' => $type->value,
        'visitable_type' => $subject->getMorphClass(),
        'visitable_id' => $subject->getKey(),
        'visitor_type' => $staff->getMorphClass(),
        'visitor_id' => $staff->id,
        'is_moderation_action' => true,
        'reason' => 'Internal note',
    ]);
}

function failModeratorChatBroadcasts(): void
{
    Broadcast::extend('failing', fn (): Broadcaster => new class implements Broadcaster
    {
        public function auth($request): mixed
        {
            return true;
        }

        public function validAuthenticationResponse($request, $result): mixed
        {
            return $result;
        }

        /**
         * @param  array<int, string>  $channels
         * @param  array<string, mixed>  $payload
         */
        public function broadcast(array $channels, $event, array $payload = []): void
        {
            throw new BroadcastException('Websocket server unreachable');
        }
    });

    config()->set('broadcasting.connections.failing', ['driver' => 'failing']);
    config()->set('broadcasting.default', 'failing');
}

it('an action entry opens a chat between the user and Moderator', function (): void {
    $staff = User::factory()->moderator()->create();
    $mod = Mod::factory()->create(['name' => 'Foo']);
    $event = moderatorChatEvent(TrackingEventType::MOD_DISABLE, $mod, $staff);

    $message = resolve(ModeratorChatService::class)->postActionEntry($event, $mod, 'Please fix the readme.')->sole();

    $moderator = User::moderatorAccount();
    $chat = Conversation::query()->moderatorChats()->sole();

    expect($chat->moderator_chat_number)->toBe(1)
        ->and($chat->hasUser($mod->owner))->toBeTrue()
        ->and($chat->hasUser($moderator))->toBeTrue()
        ->and($message->conversation_id)->toBe($chat->id)
        ->and($message->user_id)->toBe($moderator->id)
        ->and($message->author_id)->toBe($staff->id)
        ->and($message->tracking_event_id)->toBe($event->id)
        ->and($message->content)->toBe("**Mod disabled:** Foo\n\nPlease fix the readme.");
});

it('a second action while a chat is open goes into the same chat', function (): void {
    $staff = User::factory()->moderator()->create();
    $mod = Mod::factory()->create();
    $service = resolve(ModeratorChatService::class);

    $service->postActionEntry(moderatorChatEvent(TrackingEventType::MOD_DISABLE, $mod, $staff), $mod, 'First.');
    $this->travel(1)->hours();
    $service->postActionEntry(moderatorChatEvent(TrackingEventType::MOD_ENABLE, $mod, $staff), $mod, 'Second.');

    expect(Conversation::query()->moderatorChats()->count())->toBe(1)
        ->and(Conversation::query()->moderatorChats()->sole()->messages()->count())->toBe(2);
});

it('an action after the chat closed opens chat number 2', function (): void {
    $staff = User::factory()->moderator()->create();
    $mod = Mod::factory()->create();
    $service = resolve(ModeratorChatService::class);

    $service->postActionEntry(moderatorChatEvent(TrackingEventType::MOD_DISABLE, $mod, $staff), $mod, 'First.');
    Conversation::query()->moderatorChats()->sole()->update(['last_message_at' => now()->subDays(7)]);

    $service->postActionEntry(moderatorChatEvent(TrackingEventType::MOD_ENABLE, $mod, $staff), $mod, 'Second.');

    $chats = Conversation::query()->moderatorChats()->orderBy('moderator_chat_number')->get();

    expect($chats->pluck('moderator_chat_number')->all())->toBe([1, 2])
        ->and($chats[0]->messages()->count())->toBe(1)
        ->and($chats[1]->messages()->count())->toBe(1);
});

it('a chat is open at 6 days 23 hours and closed at 7 days', function (): void {
    $user = User::factory()->create();
    $staff = User::factory()->moderator()->create();
    $service = resolve(ModeratorChatService::class);
    $chat = $service->openChatFor($user);
    $service->postStaffReply($chat, $staff, 'Hello.');

    $this->travel(6)->days();
    $this->travel(23)->hours();

    expect($chat->fresh()->isClosed())->toBeFalse()
        ->and(Conversation::query()->openModeratorChats()->count())->toBe(1);

    $this->travel(1)->hours();

    expect($chat->fresh()->isClosed())->toBeTrue()
        ->and(Conversation::query()->openModeratorChats()->count())->toBe(0);
});

it('openChatFor returns the open chat when another request already created it', function (): void {
    $user = User::factory()->create();
    $moderator = User::moderatorAccount();
    $existing = Conversation::query()->create([
        'user1_id' => min($user->id, $moderator->id),
        'user2_id' => max($user->id, $moderator->id),
        'moderator_chat_number' => 1,
        'created_by' => $moderator->id,
    ]);
    Message::factory()->create([
        'conversation_id' => $existing->id,
        'user_id' => $moderator->id,
        'created_at' => now(),
    ]);

    $chat = resolve(ModeratorChatService::class)->openChatFor($user);

    expect($chat->id)->toBe($existing->id)
        ->and(Conversation::query()->where('moderator_chat_number', 2)->exists())->toBeFalse();
});

it('normal chats keep one conversation per pair', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $moderator = User::moderatorAccount();
    resolve(ModeratorChatService::class)->openChatFor($user);

    $first = Conversation::findOrCreateBetween($user, $moderator);
    $second = Conversation::findOrCreateBetween($moderator, $user);
    $third = Conversation::findOrCreateBetween($user, $other);
    $fourth = Conversation::findOrCreateBetween($other, $user);

    expect($second->id)->toBe($first->id)
        ->and($first->fresh()->moderator_chat_number)->toBe(0)
        ->and($fourth->id)->toBe($third->id)
        ->and(Conversation::query()->where('moderator_chat_number', 0)->count())->toBe(2);
});

it('a mod action reaches the owner and every co-author once each', function (): void {
    $staff = User::factory()->moderator()->create();
    $owner = User::factory()->create();
    $coAuthors = User::factory()->count(2)->create();
    $mod = Mod::factory()->create(['owner_id' => $owner->id]);
    $coAuthors->each(fn (User $coAuthor) => $mod->addCollaborator($coAuthor));

    $messages = resolve(ModeratorChatService::class)
        ->postActionEntry(moderatorChatEvent(TrackingEventType::MOD_DISABLE, $mod, $staff), $mod, 'Please fix.');

    $chatUserIds = Conversation::query()->moderatorChats()->get()
        ->map(fn (Conversation $chat): ?int => $chat->moderatorChatUser()?->id)
        ->sort()->values()->all();

    expect($messages)->toHaveCount(3)
        ->and($chatUserIds)->toBe(collect([$owner, ...$coAuthors])->pluck('id')->sort()->values()->all());
});

it('content with no owner or authors posts nothing', function (): void {
    $staff = User::factory()->moderator()->create();
    $mod = Mod::factory()->create(['owner_id' => null]);

    $messages = resolve(ModeratorChatService::class)
        ->postActionEntry(moderatorChatEvent(TrackingEventType::MOD_DISABLE, $mod, $staff), $mod, 'Please fix.');

    expect($messages)->toBeEmpty()
        ->and(Conversation::query()->count())->toBe(0)
        ->and(Message::query()->count())->toBe(0);
});

it('a recipient loaded with only its id still gets its entry under strict mode', function (): void {
    expect(Model::preventsAccessingMissingAttributes())->toBeTrue();

    $staff = User::factory()->moderator()->create();
    $mod = Mod::factory()->create(['name' => 'Foo']);
    $owner = User::query()->select('id')->findOrFail($mod->owner_id);

    $message = resolve(ModeratorChatService::class)
        ->postActionEntry(moderatorChatEvent(TrackingEventType::MOD_DISABLE, $mod, $staff), $mod, 'Please fix.', collect([$owner]))
        ->sole();

    expect($message->content)->toBe("**Mod disabled:** Foo\n\nPlease fix.")
        ->and($message->conversation->moderatorChatUser()?->id)->toBe($mod->owner_id);
});

it('account actions have no item in the header', function (): void {
    $staff = User::factory()->moderator()->create();
    $user = User::factory()->create();

    $message = resolve(ModeratorChatService::class)
        ->postActionEntry(moderatorChatEvent(TrackingEventType::USER_EMAIL_CHANGE, $user, $staff), $user, 'We updated your email.')
        ->sole();

    expect($message->content)->toBe("**Email address changed**\n\nWe updated your email.")
        ->and($message->conversation->moderatorChatUser()?->id)->toBe($user->id);
});

it('item names are escaped', function (): void {
    $staff = User::factory()->moderator()->create();
    $mod = Mod::factory()->create(['name' => '*Bold* [x]']);

    $message = resolve(ModeratorChatService::class)
        ->postActionEntry(moderatorChatEvent(TrackingEventType::MOD_DISABLE, $mod, $staff), $mod, 'Please fix.')
        ->sole();

    expect($message->content)->toBe('**Mod disabled:** \*Bold\* \[x\]'."\n\nPlease fix.");
});

it('actions without a chat title post nothing', function (): void {
    $staff = User::factory()->moderator()->create();
    $mod = Mod::factory()->create();

    $messages = resolve(ModeratorChatService::class)
        ->postActionEntry(moderatorChatEvent(TrackingEventType::MOD_FEATURE, $mod, $staff), $mod, 'Congratulations.');

    expect($messages)->toBeEmpty()
        ->and(Conversation::query()->count())->toBe(0);
});

it('a mod list entry names the list and reaches its owner', function (): void {
    $staff = User::factory()->moderator()->create();
    $list = ModList::factory()->create(['title' => 'Starter Pack']);

    $message = resolve(ModeratorChatService::class)
        ->postActionEntry(moderatorChatEvent(TrackingEventType::MOD_LIST_DISABLE, $list, $staff), $list, 'Please rename it.')
        ->sole();

    expect($message->content)->toBe("**List disabled:** Starter Pack\n\nPlease rename it.")
        ->and($message->conversation->moderatorChatUser()?->id)->toBe($list->owner_id);
});

it('an addon version entry names the addon and version and reaches its authors', function (): void {
    $staff = User::factory()->moderator()->create();
    $coAuthor = User::factory()->create();
    $addon = Addon::factory()->create(['name' => 'Bar']);
    $addon->addCollaborator($coAuthor);

    $version = AddonVersion::factory()->for($addon)->create(['version' => '1.2.3']);

    $messages = resolve(ModeratorChatService::class)
        ->postActionEntry(moderatorChatEvent(TrackingEventType::ADDON_VERSION_DISABLE, $version, $staff), $version, 'Broken link.');

    $chatUserIds = $messages->map(fn (Message $message): ?int => $message->conversation->moderatorChatUser()?->id)
        ->sort()->values()->all();

    expect($messages)->toHaveCount(2)
        ->and($messages->first()->content)->toBe("**Addon version disabled:** Bar v1.2.3\n\nBroken link.")
        ->and($chatUserIds)->toBe(collect([$addon->owner_id, $coAuthor->id])->sort()->values()->all());
});

it('a claim entry names the mod and reaches only the claimant', function (): void {
    $staff = User::factory()->moderator()->create();
    $mod = Mod::factory()->create(['name' => 'Foo']);
    $claim = ModClaim::factory()->for($mod)->create();

    $message = resolve(ModeratorChatService::class)
        ->postActionEntry(moderatorChatEvent(TrackingEventType::MOD_CLAIM_VERIFIED, $claim, $staff), $claim, 'Welcome aboard.')
        ->sole();

    expect($message->content)->toBe("**Mod claim approved:** Foo\n\nWelcome aboard.")
        ->and($message->conversation->moderatorChatUser()?->id)->toBe($claim->user_id);
});

it('an unknown subject is refused rather than posting an empty item', function (): void {
    $staff = User::factory()->moderator()->create();
    $user = User::factory()->create();
    $license = License::factory()->create();
    $event = moderatorChatEvent(TrackingEventType::MOD_DISABLE, $license, $staff);

    Exceptions::fake();

    $posted = resolve(ModeratorChatService::class)->postActionEntry($event, $license, 'Hello.', collect([$user]));

    Exceptions::assertReported(InvalidArgumentException::class);

    expect($posted)->toBeEmpty()
        ->and(Conversation::query()->count())->toBe(0)
        ->and(Message::query()->count())->toBe(0);
});

it('a moderation action still succeeds when the Moderator user cannot be created', function (): void {
    Exceptions::fake();

    User::factory()->create(['name' => 'Moderator']);
    $staff = User::factory()->moderator()->create();
    $mod = Mod::factory()->create(['disabled' => false]);

    Livewire::actingAs($staff)
        ->test('mod.action', [
            'modId' => $mod->id,
            'modName' => $mod->name,
            'modFeatured' => false,
            'modDisabled' => false,
            'modPublished' => true,
        ])
        ->set('moderationReason', 'Internal note')
        ->set('moderationUserMessage', 'Please fix the readme.')
        ->call('disable')
        ->assertHasNoErrors();

    Exceptions::assertReported(UniqueConstraintViolationException::class);

    expect($mod->refresh()->disabled)->toBeTrue()
        ->and(Message::query()->count())->toBe(0);
});

it('the service broadcasts MessageSent as Moderator', function (): void {
    Event::fake([MessageSent::class, ConversationUpdated::class]);

    $staff = User::factory()->moderator()->create(['name' => 'Staffer Alexandria']);
    $mod = Mod::factory()->create(['name' => 'Foo']);

    resolve(ModeratorChatService::class)
        ->postActionEntry(moderatorChatEvent(TrackingEventType::MOD_DISABLE, $mod, $staff), $mod, 'Please fix the readme.');

    $moderator = User::moderatorAccount();

    Event::assertDispatched(MessageSent::class, function (MessageSent $event) use ($moderator, $staff): bool {
        $payload = (string) json_encode($event->broadcastWith());

        return $event->sender->id === $moderator->id
            && ! str_contains($payload, $staff->name)
            && ! str_contains($payload, 'author_id');
    });
    Event::assertDispatched(ConversationUpdated::class);
});

it('a broadcast failure does not throw', function (): void {
    failModeratorChatBroadcasts();
    Notification::fake();

    $staff = User::factory()->moderator()->create();
    $mod = Mod::factory()->create();

    $message = resolve(ModeratorChatService::class)
        ->postActionEntry(moderatorChatEvent(TrackingEventType::MOD_DISABLE, $mod, $staff), $mod, 'Please fix.')
        ->sole();

    expect(Message::query()->whereKey($message->id)->exists())->toBeTrue();
});

it('a staff reply is stored as Moderator with its author', function (): void {
    $user = User::factory()->create();
    $staff = User::factory()->moderator()->create();
    $service = resolve(ModeratorChatService::class);
    $chat = $service->openChatFor($user);

    $message = $service->postStaffReply($chat, $staff, 'We are looking into it.');

    expect($message->conversation_id)->toBe($chat->id)
        ->and($message->user_id)->toBe(User::moderatorAccount()->id)
        ->and($message->author_id)->toBe($staff->id)
        ->and($message->tracking_event_id)->toBeNull()
        ->and($message->content)->toBe('We are looking into it.')
        ->and($chat->fresh()->last_message_id)->toBe($message->id);
});

it('a staff reply to a closed chat is refused and writes nothing', function (): void {
    $user = User::factory()->create();
    $staff = User::factory()->moderator()->create();
    $service = resolve(ModeratorChatService::class);
    $chat = $service->openChatFor($user);
    $service->postStaffReply($chat, $staff, 'Hello.');
    $chat->update(['last_message_at' => now()->subDays(ModeratorChatService::OPEN_DAYS)]);

    expect(fn (): Message => $service->postStaffReply($chat->fresh(), $staff, 'Too late.'))
        ->toThrow(LogicException::class, 'Cannot reply in a closed Moderator chat.')
        ->and($chat->messages()->count())->toBe(1);
});

it('sendMessage is denied in a closed moderator chat and allowed in an open one', function (): void {
    $user = User::factory()->create();
    $staff = User::factory()->moderator()->create();
    $service = resolve(ModeratorChatService::class);
    $chat = $service->openChatFor($user);
    $service->postStaffReply($chat, $staff, 'Hello.');

    expect(Gate::forUser($user)->allows('sendMessage', $chat->fresh()))->toBeTrue();

    $chat->update(['last_message_at' => now()->subDays(ModeratorChatService::OPEN_DAYS)]);

    expect(Gate::forUser($user)->allows('sendMessage', $chat->fresh()))->toBeFalse();
});

it("moderate is denied to regular users and to the staff member who is the chat's user", function (): void {
    $regular = User::factory()->create();
    $staffUser = User::factory()->moderator()->create();
    $otherStaff = User::factory()->moderator()->create();
    $chat = resolve(ModeratorChatService::class)->openChatFor($staffUser);
    $normalChat = Conversation::findOrCreateBetween($regular, $staffUser);

    expect(Gate::forUser($regular)->allows('moderate', $chat))->toBeFalse()
        ->and(Gate::forUser($staffUser)->allows('moderate', $chat))->toBeFalse()
        ->and(Gate::forUser($otherStaff)->allows('moderate', $chat))->toBeTrue()
        ->and(Gate::forUser($otherStaff)->allows('moderate', $normalChat))->toBeFalse();
});
