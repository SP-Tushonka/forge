<?php

declare(strict_types=1);

use App\Events\MessageReactionsUpdated;
use App\Models\Conversation;
use App\Models\Emoji;
use App\Models\Message;
use App\Models\Reaction;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Services\ModeratorChatService;
use App\Services\ReactionSummaryService;
use App\Services\UserBlockingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

function chatAs(User $viewer, Conversation $conversation): Testable
{
    return Livewire::actingAs($viewer)->test('pages::chat', ['conversationHash' => $conversation->hash_id]);
}

function messageReactionCount(): int
{
    return Reaction::query()->where('reactable_type', Message::class)->count();
}

/**
 * An open Moderator chat for the user, holding one staff reply sent as the Moderator account.
 *
 * @return array{Conversation, Message}
 */
function moderatorChatWithReply(User $user): array
{
    $service = resolve(ModeratorChatService::class);
    $chat = $service->openChatFor($user);
    $reply = $service->postStaffReply($chat, User::factory()->moderator()->create(), 'Please fix the readme.');

    return [$chat, $reply];
}

beforeEach(function (): void {
    $this->withoutDefer();
    resolve(ReactionSummaryService::class)->forgetWhitelist();

    $this->alice = User::factory()->create();
    $this->bob = User::factory()->create();
    $this->conversation = Conversation::findOrCreateBetween($this->alice, $this->bob, $this->alice);
    $this->aliceMessage = $this->conversation->messages()->create(['user_id' => $this->alice->id, 'content' => 'Pushed a fix']);
    $this->bobMessage = $this->conversation->messages()->create(['user_id' => $this->bob->id, 'content' => 'Works now, thanks']);

    $this->heart = Emoji::query()->where('shortcode', 'heart')->sole();
    $this->fire = Emoji::query()->where('shortcode', 'fire')->sole();
});

describe('Reacting to a message', function (): void {
    it('reacts to the other person\'s message', function (): void {
        chatAs($this->alice, $this->conversation)
            ->call('toggleReaction', 'message', $this->bobMessage->id, $this->heart->id)
            ->assertSuccessful();

        $reaction = Reaction::query()->sole();

        expect($reaction->reactable_type)->toBe(Message::class)
            ->and($reaction->reactable_id)->toBe($this->bobMessage->id)
            ->and($reaction->user_id)->toBe($this->alice->id);
    });

    it('removes the reaction when the same emoji is picked again', function (): void {
        chatAs($this->alice, $this->conversation)
            ->call('toggleReaction', 'message', $this->bobMessage->id, $this->heart->id)
            ->call('toggleReaction', 'message', $this->bobMessage->id, $this->heart->id);

        expect(messageReactionCount())->toBe(0);
    });

    it('swaps the reaction when another emoji is picked', function (): void {
        chatAs($this->alice, $this->conversation)
            ->call('toggleReaction', 'message', $this->bobMessage->id, $this->heart->id)
            ->call('toggleReaction', 'message', $this->bobMessage->id, $this->fire->id);

        expect(Reaction::query()->sole()->emoji_id)->toBe($this->fire->id);
    });

    it('writes no tracking event', function (): void {
        $page = chatAs($this->alice, $this->conversation);
        $before = TrackingEvent::query()->count();

        $page->call('toggleReaction', 'message', $this->bobMessage->id, $this->heart->id);

        expect(messageReactionCount())->toBe(1)
            ->and(TrackingEvent::query()->count())->toBe($before);
    });
});

describe('Refused reactions', function (): void {
    it('refuses a reaction to your own message', function (): void {
        chatAs($this->alice, $this->conversation)
            ->call('toggleReaction', 'message', $this->aliceMessage->id, $this->heart->id);

        expect(messageReactionCount())->toBe(0);
    });

    it('refuses a reaction once either side has blocked the other', function (string $blocker): void {
        [$by, $blocked] = $blocker === 'alice' ? [$this->alice, $this->bob] : [$this->bob, $this->alice];
        resolve(UserBlockingService::class)->blockUser($by, $blocked);

        chatAs($this->alice, $this->conversation)
            ->call('toggleReaction', 'message', $this->bobMessage->id, $this->heart->id);

        expect(messageReactionCount())->toBe(0);
    })->with(['alice', 'bob']);

    it('refuses a reaction in a Moderator chat', function (): void {
        [$chat, $reply] = moderatorChatWithReply($this->alice);

        chatAs($this->alice, $chat)
            ->call('toggleReaction', 'message', $reply->id, $this->heart->id);

        expect(messageReactionCount())->toBe(0);
    });

    it('refuses a message from another conversation', function (): void {
        $carol = User::factory()->create();
        $elsewhere = Conversation::findOrCreateBetween($carol, $this->bob, $carol)
            ->messages()->create(['user_id' => $this->bob->id, 'content' => 'Hi Carol']);

        chatAs($this->alice, $this->conversation)
            ->call('toggleReaction', 'message', $elsewhere->id, $this->heart->id)
            ->assertNotFound();

        expect(messageReactionCount())->toBe(0);
    });

    it('refuses a non-participant', function (): void {
        $carol = User::factory()->create();

        expect(Gate::forUser($carol)->denies('react', $this->bobMessage))->toBeTrue();
    });

    it('refuses an emoji restricted on message reactions', function (): void {
        $this->fire->update(['allow_message_reactions' => false]);
        resolve(ReactionSummaryService::class)->forgetWhitelist();

        chatAs($this->alice, $this->conversation)
            ->call('toggleReaction', 'message', $this->bobMessage->id, $this->fire->id);

        expect(messageReactionCount())->toBe(0);
    });

    it('ignores a message that no longer exists', function (): void {
        $page = chatAs($this->alice, $this->conversation);
        DB::table('messages')->where('id', $this->bobMessage->id)->delete();

        $page->call('toggleReaction', 'message', $this->bobMessage->id, $this->heart->id)
            ->assertSuccessful();

        expect(messageReactionCount())->toBe(0);
    });
});

describe('The reaction bar in the chat', function (): void {
    it('offers the smiley on the other person\'s message only', function (): void {
        chatAs($this->alice, $this->conversation)
            ->assertSeeHtml('data-test="reaction-add-'.$this->bobMessage->id.'"')
            ->assertDontSeeHtml('data-test="reaction-add-'.$this->aliceMessage->id.'"');
    });

    it('shows the other person\'s reaction under your own message', function (): void {
        $this->aliceMessage->reactions()->create(['user_id' => $this->bob->id, 'emoji_id' => $this->fire->id]);

        chatAs($this->alice, $this->conversation)
            ->assertSeeHtml('data-test="reaction-chip-'.$this->aliceMessage->id.'-fire"');
    });

    it('keeps chips but drops the smiley once the conversation is blocked', function (): void {
        $this->bobMessage->reactions()->create(['user_id' => $this->alice->id, 'emoji_id' => $this->heart->id]);
        resolve(UserBlockingService::class)->blockUser($this->bob, $this->alice);

        chatAs($this->alice, $this->conversation)
            ->assertSeeHtml('data-test="reaction-chip-'.$this->bobMessage->id.'-heart"')
            ->assertDontSeeHtml('data-test="reaction-add-')
            ->assertDontSeeHtml('data-test="reactable-bubble-');
    });

    it('leaves the bubble plain when every emoji is restricted for messages', function (): void {
        Emoji::query()->update(['allow_message_reactions' => false]);
        resolve(ReactionSummaryService::class)->forgetWhitelist();

        chatAs($this->alice, $this->conversation)
            ->assertDontSeeHtml('data-test="reactable-bubble-')
            ->assertDontSeeHtml('data-test="reaction-add-');
    });

    it('renders no reaction bar in a Moderator chat', function (): void {
        [$chat] = moderatorChatWithReply($this->alice);

        chatAs($this->alice, $chat)
            ->assertSee('Please fix the readme.')
            ->assertDontSeeHtml('data-test="reaction-add-')
            ->assertDontSeeHtml('data-test="reactable-bubble-');
    });

    it('shows reactions on messages loaded with load more', function (): void {
        // Time is frozen in tests and the factory backdates at random, so both sides get explicit times.
        $this->conversation->messages()->update(['created_at' => now()->subHour()]);
        Message::factory()->count(21)->create(['conversation_id' => $this->conversation->id, 'user_id' => $this->bob->id, 'created_at' => now()]);

        chatAs($this->alice, $this->conversation)
            ->assertDontSeeHtml('data-test="reaction-add-'.$this->bobMessage->id.'"')
            ->call('loadMoreMessages')
            ->call('toggleReaction', 'message', $this->bobMessage->id, $this->heart->id)
            ->assertSeeHtml('data-test="reaction-chip-'.$this->bobMessage->id.'-heart"');
    });

    it('broadcasts the change to the conversation', function (): void {
        Event::fake([MessageReactionsUpdated::class]);

        chatAs($this->alice, $this->conversation)
            ->call('toggleReaction', 'message', $this->bobMessage->id, $this->heart->id);

        Event::assertDispatched(MessageReactionsUpdated::class, fn (MessageReactionsUpdated $event): bool => $event->conversation->is($this->conversation)
            && $event->broadcastOn()[0]->name === 'private-conversation.'.$this->conversation->hash_id);
    });

    it('refreshes on the broadcast without scrolling', function (): void {
        $page = chatAs($this->alice, $this->conversation);
        $this->aliceMessage->reactions()->create(['user_id' => $this->bob->id, 'emoji_id' => $this->fire->id]);

        $page->call('handleReactionsUpdated', ['conversation_hash_id' => $this->conversation->hash_id])
            ->assertSeeHtml('data-test="reaction-chip-'.$this->aliceMessage->id.'-fire"')
            ->assertNotDispatched('messages-updated');
    });

    it('listens for reaction updates on the open conversation', function (): void {
        $listeners = chatAs($this->alice, $this->conversation)->instance()->getListeners();

        expect($listeners)->toHaveKey(sprintf('echo-private:conversation.%s,MessageReactionsUpdated', $this->conversation->hash_id));
    });
});

describe('Live updates after switching conversations', function (): void {
    beforeEach(function (): void {
        $this->carol = User::factory()->create();
        $this->other = Conversation::findOrCreateBetween($this->alice, $this->carol, $this->alice);
        $this->otherMessage = $this->other->messages()->create(['user_id' => $this->alice->id, 'content' => 'Hi Carol']);
    });

    it('subscribes to reaction updates for every conversation when the page loads', function (): void {
        // Livewire hands listeners to the browser only on the first load, so a conversation opened later from the
        // sidebar has to be in that first list.
        $listeners = chatAs($this->alice, $this->conversation)->instance()->getListeners();

        expect($listeners)->toHaveKey(sprintf('echo-private:conversation.%s,MessageReactionsUpdated', $this->other->hash_id));
    });

    it('ignores an update for the conversation it switched away from', function (): void {
        $this->otherMessage->reactions()->create(['user_id' => $this->carol->id, 'emoji_id' => $this->fire->id]);

        chatAs($this->alice, $this->conversation)
            ->call('switchConversation', $this->other->hash_id)
            ->dispatch(sprintf('echo-private:conversation.%s,MessageReactionsUpdated', $this->conversation->hash_id), ['conversation_hash_id' => $this->conversation->hash_id])
            ->assertSuccessful();
    });

    it('refreshes a conversation opened from the sidebar', function (): void {
        $page = chatAs($this->alice, $this->conversation)->call('switchConversation', $this->other->hash_id);
        $this->otherMessage->reactions()->create(['user_id' => $this->carol->id, 'emoji_id' => $this->fire->id]);

        $page->dispatch(sprintf('echo-private:conversation.%s,MessageReactionsUpdated', $this->other->hash_id), ['conversation_hash_id' => $this->other->hash_id])
            ->assertSeeHtml('data-test="reaction-chip-'.$this->otherMessage->id.'-fire"');
    });
});
