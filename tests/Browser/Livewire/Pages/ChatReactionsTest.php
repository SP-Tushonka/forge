<?php

declare(strict_types=1);

use App\Models\Conversation;
use App\Models\Emoji;
use App\Models\User;
use App\Services\ReactionSummaryService;
use Pest\Browser\Api\AwaitableWebpage;

/**
 * Evaluates a JS condition in the chat, where rect(testId) is the box of [data-test="testId"] and area is the box of
 * the message list.
 */
function chatLayout(AwaitableWebpage $page, string $condition): bool
{
    return $page->script(<<<JS
        (() => {
            const rect = (id) => document.querySelector('[data-test="' + id + '"]').getBoundingClientRect();
            const area = document.getElementById('messages-container').getBoundingClientRect();

            return {$condition};
        })()
        JS);
}

function chatPickerFits(AwaitableWebpage $page, int $id): bool
{
    return chatLayout($page, "(p => p.left >= area.left && p.right <= area.right && p.top >= area.top && p.bottom <= area.bottom)(rect('reaction-picker-{$id}'))");
}

function smileyOpacity(AwaitableWebpage $page, int $id): string
{
    return $page->script("getComputedStyle(document.querySelector('[data-test=\"reaction-add-{$id}\"]')).opacity");
}

/**
 * Dispatches a finger event (pointer*) or a click/contextmenu at the centre of the visible part of the message's
 * bubble, or of an element inside it, and returns false when the page called preventDefault on it.
 */
function touchMessage(AwaitableWebpage $page, int $id, string $type, int $moveBy = 0, string $inside = ''): bool
{
    $selector = mb_trim(sprintf('[data-test="reactable-bubble-%d"] %s', $id, $inside));

    return $page->script(<<<JS
        (() => {
            const el = document.querySelector('{$selector}');
            const area = document.getElementById('messages-container').getBoundingClientRect();
            const rect = el.getBoundingClientRect();
            const top = Math.max(rect.top, area.top);
            const box = { left: rect.left, width: rect.width, top, height: Math.min(rect.bottom, area.bottom) - top };
            const Event = '{$type}'.startsWith('pointer') ? PointerEvent : MouseEvent;

            return el.dispatchEvent(new Event('{$type}', {
                bubbles: true,
                cancelable: true,
                pointerType: 'touch',
                pointerId: 1,
                isPrimary: true,
                clientX: box.left + box.width / 2,
                clientY: box.top + box.height / 2 + {$moveBy},
            }));
        })()
        JS);
}

function stubClipboard(AwaitableWebpage $page, bool $works = true): void
{
    $write = $works
        ? '(text) => { window.copied = text; return Promise.resolve(); }'
        : '() => Promise.reject(new Error("denied"))';

    $page->script("Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: {$write} } })");
}

beforeEach(function (): void {
    $this->alice = User::factory()->create(['name' => 'Alice Reacts']);
    $this->bob = User::factory()->create(['name' => 'Bob Writes']);
    $this->conversation = Conversation::findOrCreateBetween($this->alice, $this->bob, $this->alice);
    $this->aliceMessage = $this->conversation->messages()->create(['user_id' => $this->alice->id, 'content' => 'Pushed a fix for the crash']);
    $this->bobMessage = $this->conversation->messages()->create(['user_id' => $this->bob->id, 'content' => 'Works now, thanks!']);
    $this->heart = Emoji::query()->where('shortcode', 'heart')->sole();
});

describe('On PC', function (): void {
    it('reacts from the smiley beside the other person\'s message', function (): void {
        $this->actingAs($this->alice);
        $id = $this->bobMessage->id;

        $page = visit(route('chat', ['conversationHash' => $this->conversation->hash_id]))
            ->on()->desktop()->resize(1280, 900)
            ->assertPresent(sprintf('[data-test="reaction-add-%d"]', $id))
            ->assertNotPresent(sprintf('[data-test="reaction-add-%d"]', $this->aliceMessage->id))
            ->hover(sprintf('[data-test="reactable-bubble-%d"]', $id))
            ->click(sprintf('[data-test="reaction-add-%d"]', $id))
            ->assertVisible(sprintf('[data-test="reaction-picker-%d"]', $id))
            ->assertMissing(sprintf('[data-test="reaction-copy-%d"]', $id))
            ->wait(0.5)
            ->screenshot(false, 'chat-reactions-picker-open')
            ->click(sprintf('[data-test="reaction-pick-%d-heart"]', $id))
            ->wait(1)
            ->assertSeeIn(sprintf('[data-test="reaction-chip-%d-heart"]', $id), '1')
            ->screenshot(false, 'chat-reactions-after-react');

        $page->assertNoJavaScriptErrors();
    });

    it('hides the smiley until the message is hovered', function (): void {
        $this->actingAs($this->alice);
        $id = $this->bobMessage->id;

        $page = visit(route('chat', ['conversationHash' => $this->conversation->hash_id]))
            ->on()->desktop()->resize(1280, 900)
            ->wait(0.3);

        expect(smileyOpacity($page, $id))->toBe('0');

        $page->hover(sprintf('[data-test="reactable-bubble-%d"]', $id))->wait(0.3);

        expect(smileyOpacity($page, $id))->toBe('1');
    });

    it('shows the smiley when it gets keyboard focus', function (): void {
        $this->actingAs($this->alice);
        $id = $this->bobMessage->id;

        $page = visit(route('chat', ['conversationHash' => $this->conversation->hash_id]))
            ->on()->desktop()->resize(1280, 900);

        $page->script(sprintf('document.querySelector(\'[data-test="reaction-add-%d"]\').focus()', $id));
        $page->wait(0.3);

        expect(smileyOpacity($page, $id))->toBe('1');
    });

    it('keeps the picker inside the message area on a long newest message', function (): void {
        $long = $this->conversation->messages()->create(['user_id' => $this->bob->id, 'content' => mb_trim(str_repeat('A long line of text. ', 40))]);
        $this->actingAs($this->alice);

        $page = visit(route('chat', ['conversationHash' => $this->conversation->hash_id]))
            ->on()->desktop()->resize(1024, 768)
            ->hover(sprintf('[data-test="reactable-bubble-%d"]', $long->id))
            ->click(sprintf('[data-test="reaction-add-%d"]', $long->id))
            ->wait(0.5);

        expect(chatPickerFits($page, $long->id))->toBeTrue();
    });

    it('keeps a tall picker inside the message area when the other person wrote first', function (): void {
        // Thirty emoji make the picker three rows tall, more than the room on either side of the smiley.
        Emoji::factory()->count(25)->create();
        resolve(ReactionSummaryService::class)->forgetWhitelist();
        $this->aliceMessage->delete();
        $this->actingAs($this->alice);
        $id = $this->bobMessage->id;

        $page = visit(route('chat', ['conversationHash' => $this->conversation->hash_id]))
            ->on()->desktop()->resize(1280, 900)
            ->hover(sprintf('[data-test="reactable-bubble-%d"]', $id))
            ->click(sprintf('[data-test="reaction-add-%d"]', $id))
            ->wait(0.5);

        expect(chatPickerFits($page, $id))->toBeTrue();
    });

    it('puts the reaction on the time line, right of the time', function (): void {
        $this->bobMessage->reactions()->create(['user_id' => $this->alice->id, 'emoji_id' => $this->heart->id]);
        $this->actingAs($this->alice);
        $id = $this->bobMessage->id;

        $page = visit(route('chat', ['conversationHash' => $this->conversation->hash_id]))
            ->on()->desktop()->resize(1280, 900)
            ->assertSeeIn(sprintf('[data-test="reaction-chip-%d-heart"]', $id), '1');

        expect(chatLayout($page, "((c, t) => Math.abs((c.top + c.bottom) / 2 - (t.top + t.bottom) / 2) <= 4 && c.left > t.right)(rect('reaction-chip-{$id}-heart'), rect('message-time-{$id}'))"))->toBeTrue();
    });

    it('shows the other person\'s reaction under your own message, left of the time and without a smiley', function (): void {
        $this->bobMessage->reactions()->create(['user_id' => $this->alice->id, 'emoji_id' => $this->heart->id]);
        $this->actingAs($this->bob);
        $id = $this->bobMessage->id;

        $page = visit(route('chat', ['conversationHash' => $this->conversation->hash_id]))
            ->on()->desktop()->resize(1280, 900)
            ->assertSeeIn(sprintf('[data-test="reaction-chip-%d-heart"]', $id), '1')
            ->assertNotPresent(sprintf('[data-test="reaction-add-%d"]', $id))
            ->screenshot(false, 'chat-reactions-own-message')
            ->assertNoJavaScriptErrors();

        expect(chatLayout($page, "((c, t) => Math.abs((c.top + c.bottom) / 2 - (t.top + t.bottom) / 2) <= 4 && c.right < t.left)(rect('reaction-chip-{$id}-heart'), rect('message-time-{$id}'))"))->toBeTrue();
    });

    it('keeps a plain message to the bubble and the time line', function (): void {
        $this->actingAs($this->alice);
        $id = $this->bobMessage->id;

        $page = visit(route('chat', ['conversationHash' => $this->conversation->hash_id]))
            ->on()->desktop()->resize(1280, 900)
            ->wait(0.3);

        expect(chatLayout($page, "rect('message-time-{$id}').top - rect('reactable-bubble-{$id}').bottom <= 8"))->toBeTrue();
    });

    it('leaves right-click alone on PC', function (): void {
        $this->actingAs($this->alice);
        $id = $this->bobMessage->id;

        $page = visit(route('chat', ['conversationHash' => $this->conversation->hash_id]))
            ->on()->desktop()->resize(1280, 900)
            ->wait(0.3);

        expect(touchMessage($page, $id, 'contextmenu'))->toBeTrue();

        $page->wait(0.3)->assertMissing(sprintf('[data-test="reaction-picker-%d"]', $id));
    });
});

describe('On phones', function (): void {
    beforeEach(function (): void {
        // Staff can whitelist many emoji; a long list makes the picker as wide as it gets.
        Emoji::factory()->count(7)->create();
        resolve(ReactionSummaryService::class)->forgetWhitelist();
        $this->actingAs($this->alice);
    });

    it('opens the picker by holding the other person\'s message', function (int $width, int $height): void {
        $id = $this->bobMessage->id;
        $picker = sprintf('[data-test="reaction-picker-%d"]', $id);

        $page = visit(route('chat', ['conversationHash' => $this->conversation->hash_id]))
            ->on()->mobile()->resize($width, $height)
            ->assertMissing(sprintf('[data-test="reaction-add-%d"]', $id));

        touchMessage($page, $id, 'pointerdown');
        $page->wait(0.7)->assertVisible($picker);

        // Lifting the finger can fire a click on the bubble, which must not close the picker it just opened.
        touchMessage($page, $id, 'pointerup');
        touchMessage($page, $id, 'click');
        $page->wait(0.3)->assertVisible($picker);

        expect(chatPickerFits($page, $id))->toBeTrue();

        $page->screenshot(false, "chat-reactions-mobile-{$width}-picker")
            ->click(sprintf('[data-test="reaction-pick-%d-heart"]', $id))
            ->wait(1)
            ->assertSeeIn(sprintf('[data-test="reaction-chip-%d-heart"]', $id), '1')
            ->screenshot(false, "chat-reactions-mobile-{$width}-after")
            ->assertNoJavaScriptErrors();
    })->with([
        'small Android' => [360, 740],
        'iPhone' => [390, 844],
    ]);

    it('keeps the picker on screen when holding the first message', function (): void {
        $this->aliceMessage->delete();
        $id = $this->bobMessage->id;

        $page = visit(route('chat', ['conversationHash' => $this->conversation->hash_id]))
            ->on()->mobile()->resize(360, 740);

        touchMessage($page, $id, 'pointerdown');
        $page->wait(0.7);

        expect(chatPickerFits($page, $id))->toBeTrue();
    });

    it('opens the picker by the finger on a message taller than the screen', function (): void {
        $tall = $this->conversation->messages()->create([
            'user_id' => $this->bob->id,
            'content' => implode("\n\n", array_fill(0, 40, 'A line from a long pasted log.')),
        ]);

        $page = visit(route('chat', ['conversationHash' => $this->conversation->hash_id]))
            ->on()->mobile()->resize(390, 844);

        touchMessage($page, $tall->id, 'pointerdown');
        $page->wait(0.7);

        expect(chatPickerFits($page, $tall->id))->toBeTrue();
    });

    it('closes the first picker when another message is held', function (): void {
        $second = $this->conversation->messages()->create(['user_id' => $this->bob->id, 'content' => 'One more thing']);
        $first = sprintf('[data-test="reaction-picker-%d"]', $this->bobMessage->id);

        $page = visit(route('chat', ['conversationHash' => $this->conversation->hash_id]))
            ->on()->mobile()->resize(390, 844);

        touchMessage($page, $this->bobMessage->id, 'pointerdown');
        $page->wait(0.7)->assertVisible($first);

        touchMessage($page, $second->id, 'pointerdown');
        $page->wait(0.7)
            ->assertMissing($first)
            ->assertVisible(sprintf('[data-test="reaction-picker-%d"]', $second->id));
    });

    it('ignores a short tap', function (): void {
        $id = $this->bobMessage->id;

        $page = visit(route('chat', ['conversationHash' => $this->conversation->hash_id]))
            ->on()->mobile()->resize(390, 844);

        touchMessage($page, $id, 'pointerdown');
        touchMessage($page, $id, 'pointerup');

        $page->wait(0.7)->assertMissing(sprintf('[data-test="reaction-picker-%d"]', $id));
    });

    it('cancels the hold when the finger moves', function (): void {
        $id = $this->bobMessage->id;

        $page = visit(route('chat', ['conversationHash' => $this->conversation->hash_id]))
            ->on()->mobile()->resize(390, 844);

        touchMessage($page, $id, 'pointerdown');
        touchMessage($page, $id, 'pointermove', moveBy: 30);

        $page->wait(0.7)->assertMissing(sprintf('[data-test="reaction-picker-%d"]', $id));
    });

    it('opens the picker from the phone\'s own long-press', function (): void {
        $id = $this->bobMessage->id;

        $page = visit(route('chat', ['conversationHash' => $this->conversation->hash_id]))
            ->on()->mobile()->resize(390, 844);

        touchMessage($page, $id, 'pointerdown');

        expect(touchMessage($page, $id, 'contextmenu'))->toBeFalse();

        // Read once rather than assertVisible, which retries until the 500 ms hold timer opens the picker anyway.
        $page->wait(0.1);

        expect($page->script("getComputedStyle(document.querySelector('[data-test=\"reaction-picker-{$id}\"]')).display"))->not->toBe('none');
    });

    it('leaves a hold on a link to the phone', function (): void {
        $link = $this->conversation->messages()->create(['user_id' => $this->bob->id, 'content' => 'Read [the guide](https://example.com/guide)']);

        $page = visit(route('chat', ['conversationHash' => $this->conversation->hash_id]))
            ->on()->mobile()->resize(390, 844);

        touchMessage($page, $link->id, 'pointerdown', inside: 'a');

        $page->wait(0.7)->assertMissing(sprintf('[data-test="reaction-picker-%d"]', $link->id));
    });

    it('copies the message text from the picker', function (): void {
        $id = $this->bobMessage->id;

        $page = visit(route('chat', ['conversationHash' => $this->conversation->hash_id]))
            ->on()->mobile()->resize(390, 844);

        stubClipboard($page);
        touchMessage($page, $id, 'pointerdown');
        $page->wait(0.7)
            ->click(sprintf('[data-test="reaction-copy-%d"]', $id))
            ->wait(0.5)
            ->assertMissing(sprintf('[data-test="reaction-picker-%d"]', $id))
            ->assertSee('Message copied.');

        expect($page->script('window.copied'))->toBe('Works now, thanks!');
    });

    it('tells you when copying fails', function (): void {
        $id = $this->bobMessage->id;

        $page = visit(route('chat', ['conversationHash' => $this->conversation->hash_id]))
            ->on()->mobile()->resize(390, 844);

        stubClipboard($page, works: false);
        touchMessage($page, $id, 'pointerdown');
        $page->wait(0.7)
            ->click(sprintf('[data-test="reaction-copy-%d"]', $id))
            ->wait(0.5)
            ->assertSee('Could not copy the message.');
    });
});
