<?php

declare(strict_types=1);

use App\Enums\ModDiscordThreadStatus;
use App\Models\DiscordAuthor;
use App\Models\DiscordBotStatus;
use App\Models\DiscordMessage;
use App\Models\DiscordThread;
use App\Models\DiscordViewer;
use App\Models\ModDiscordThread;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

beforeEach(function (): void {
    config(['discord-panel.enabled' => true, 'discord-panel.guild_id' => '1449152187339276000']);

    DiscordBotStatus::factory()->healthy()->create();
    DiscordViewer::factory()->create(['discord_user_id' => 1449152187339276001]);
    $this->viewer = discordUser(1449152187339276001);

    $this->base = 1449152187339276100;
    $this->mod = panelMod(['id' => $this->base - 50, 'name' => 'Realism support']);
    $this->thread = DiscordThread::query()->findOrFail($this->base - 50);
    $this->author = DiscordAuthor::factory()->create(['display_name' => 'Polar_Fox']);

    $this->seedMessages = fn (int $count, int $firstId): mixed => DiscordMessage::factory()
        ->count($count)
        ->sequence(fn (Sequence $sequence): array => ['id' => $firstId + $sequence->index])
        ->create(['thread_id' => $this->thread->id, 'author_id' => $this->author->id]);

    $this->panel = fn (?User $user = null, ?int $modId = null) => $user instanceof User
        ? Livewire::withoutLazyLoading()->actingAs($user)->test('mod.discord-thread-panel', ['modId' => $modId ?? $this->mod->id])
        : Livewire::withoutLazyLoading()->test('mod.discord-thread-panel', ['modId' => $modId ?? $this->mod->id]);
});

it('renders nothing with the feature off or without an approved thread', function (): void {
    ($this->seedMessages)(1, $this->base + 1);
    $pending = panelMod(state: 'pending');

    config(['discord-panel.enabled' => false]);

    ($this->panel)($this->viewer)
        ->assertDontSee('Discord Discussion')
        ->assertDontSee('Discord discussion unavailable')
        ->assertDontSeeHtml('data-message-id');

    config(['discord-panel.enabled' => true]);

    ($this->panel)($this->viewer, $pending->id)
        ->assertDontSee('Discord Discussion')
        ->assertDontSee('Discord discussion unavailable');
});

it('renders one root element for Livewire to attach to', function (): void {
    ($this->seedMessages)(1, $this->base + 1);

    expect(mb_ltrim(($this->panel)($this->viewer)->html()))->toMatch('/^<div\b[^>]*\bwire:id="/')
        ->and(mb_ltrim(($this->panel)()->html()))->toMatch('/^<div\b[^>]*\bwire:id="/');
});

it('embeds the panel on the mod page only with the feature on', function (): void {
    $url = route('mod.show', ['modId' => $this->mod->id, 'slug' => $this->mod->slug]);

    $this->actingAs($this->viewer)->get($url)->assertSeeLivewire('mod.discord-thread-panel');

    config(['discord-panel.enabled' => false]);

    $this->actingAs($this->viewer)->get($url)->assertDontSeeLivewire('mod.discord-thread-panel');
});

it('asks a guest to log in with Discord', function (): void {
    ($this->panel)()
        ->assertSee('Log in with Discord')
        ->assertSeeHtml('href="'.e(route('login.socialite', ['provider' => 'discord'])).'"')
        ->assertDontSee('Realism support');
});

it('offers the link flow to a signed-in user without a Discord connection', function (): void {
    config(['discord-panel.invite_url' => 'https://discord.gg/test-invite']);

    ($this->panel)(User::factory()->create())
        ->assertSee('To read it here, link your Discord account.')
        ->assertSeeHtml('href="'.e(route('discord.link', ['return' => $this->mod->detail_url])).'"')
        ->assertSeeHtml('data-test="discord-panel-link"')
        ->assertDontSeeHtml('data-test="discord-panel-login"')
        ->assertDontSeeHtml('data-test="discord-panel-join"')
        ->assertDontSee('Realism support');
});

it('sends a member without a password to the profile section instead of the link route', function (): void {
    ($this->panel)(User::factory()->create(['password' => null]))
        ->assertSeeHtml('href="'.e(route('profile.show').'#connected-accounts').'"')
        ->assertDontSeeHtml('href="'.e(route('discord.link', ['return' => $this->mod->detail_url])).'"');
});

it('shows the role name and invite link to a linked user who is not a viewer', function (): void {
    config(['discord-panel.access_role_name' => 'Verified', 'discord-panel.invite_url' => 'https://discord.gg/test-invite']);

    ($this->panel)(discordUser(1449152187339276002))
        ->assertSee('get the Verified role')
        ->assertSeeHtml('href="https://discord.gg/test-invite"')
        ->assertDontSee('Log in with Discord')
        ->assertDontSee('Realism support');
});

it('says the discussion is unavailable when the heartbeat is stale', function (): void {
    ($this->seedMessages)(1, $this->base + 1);
    DiscordBotStatus::query()->update(['beat_at' => now()->subSeconds(301)]);

    ($this->panel)($this->viewer)
        ->assertSee('Discord discussion unavailable')
        ->assertDontSeeHtml('data-message-id');
});

it('shows a viewer the thread with the newest 50 messages', function (): void {
    ($this->seedMessages)(51, $this->base + 1);

    ($this->panel)($this->viewer)
        ->assertSee('Realism support')
        ->assertSee('Reply in Discord')
        ->assertSeeHtml('href="'.e($this->thread->url()).'"')
        ->assertSeeHtml('wire:key="discord-thread-'.$this->thread->id.'"')
        ->assertSeeHtml('wire:key="discord-list-'.$this->thread->id.'-0"')
        ->assertSeeHtml('data-message-id="'.($this->base + 51).'"')
        ->assertSeeHtml('data-message-id="'.($this->base + 2).'"')
        ->assertDontSeeHtml('data-message-id="'.($this->base + 1).'"');
});

it('renders a message ID above 2^53 exactly', function (): void {
    DiscordMessage::factory()->create(['id' => 1449152187339276299, 'thread_id' => $this->thread->id]);

    ($this->panel)($this->viewer)->assertSeeHtml('data-message-id="1449152187339276299"');
});

it('escapes HTML in message content', function (): void {
    DiscordMessage::factory()->create(['thread_id' => $this->thread->id, 'content' => '<img src=x onerror=alert(1)>']);

    ($this->panel)($this->viewer)
        ->assertSeeHtml('&lt;img src=x onerror=alert(1)&gt;')
        ->assertDontSeeHtml('<img src=x');
});

it('loads older pages and reports the start of the thread', function (): void {
    ($this->seedMessages)(101, $this->base + 1);
    $component = ($this->panel)($this->viewer);

    $page = $component->call('older', (string) ($this->base + 52))->effects['returns'][0];
    $firstLoaded = (string) ($this->base + 52);

    expect($page['atStart'])->toBeFalse()
        ->and($page['html'])->toContain('data-message-id="'.($this->base + 2).'"')
        ->toContain('data-message-id="'.($this->base + 51).'"')
        ->not->toContain('data-message-id="'.($this->base + 1).'"')
        ->and($page['html'])->toContain('Polar_Fox')
        ->and(json_encode($page['changed']))->toStartWith('{"'.$firstLoaded.'":')
        ->and($page['changed'][$firstLoaded])->toContain('data-message-id="'.$firstLoaded.'"')
        ->not->toContain('Polar_Fox');

    $start = $component->call('older', (string) ($this->base + 2))->effects['returns'][0];

    expect($start['atStart'])->toBeTrue()
        ->and($start['loading'])->toBeFalse()
        ->and($start['html'])->toContain('data-message-id="'.($this->base + 1).'"');

    $empty = $component->call('older', (string) ($this->base + 1))->effects['returns'][0];

    expect($empty['atStart'])->toBeTrue()
        ->and($empty['loading'])->toBeFalse()
        ->and($empty['changed'])->toBe([]);
});

describe('while the first backfill runs', function (): void {
    beforeEach(function (): void {
        $this->thread->update(['backfilled_at' => null]);
    });

    it('shows Loading messages while nothing is stored', function (): void {
        $html = ($this->panel)($this->viewer)
            ->assertSee('Loading messages...')
            ->assertDontSee('Message history loading...')
            ->assertSeeHtml('data-at-start="false"')
            ->html();

        expect($html)->not->toMatch('/<div\s+data-history-loading\s+hidden/');
    });

    it('shows the newest messages under the history label', function (): void {
        ($this->seedMessages)(10, $this->base + 1);

        $html = ($this->panel)($this->viewer)
            ->assertSee('Message history loading...')
            ->assertSeeHtml('data-at-start="false"')
            ->assertSeeHtml('data-message-id="'.($this->base + 1).'"')
            ->assertSeeHtml('data-message-id="'.($this->base + 10).'"')
            ->html();

        expect($html)->not->toMatch('/<div\s+data-history-loading\s+hidden/');
    });

    it('keeps the history label hidden above a full page', function (): void {
        ($this->seedMessages)(51, $this->base + 1);

        expect(($this->panel)($this->viewer)->html())->toMatch('/<div\s+data-history-loading\s+hidden/');
    });

    it('does not claim the starter message was deleted', function (): void {
        $this->thread->update(['has_starter_message' => true]);
        ($this->seedMessages)(10, $this->base + 1);

        ($this->panel)($this->viewer)->assertDontSee('Original message was deleted');
    });

    it('says a quoted message is still loading rather than deleted', function (): void {
        DiscordMessage::factory()->create([
            'id' => $this->base + 5,
            'thread_id' => $this->thread->id,
            'author_id' => $this->author->id,
            'reply_to_id' => $this->base + 1,
        ]);

        ($this->panel)($this->viewer)
            ->assertSee('Original message loading...')
            ->assertDontSee('Original message was deleted');

        $this->thread->update(['backfilled_at' => now()]);

        ($this->panel)($this->viewer)
            ->assertSee('Original message was deleted')
            ->assertDontSee('Original message loading...');
    });

    it('reports loading instead of the thread start for older pages', function (): void {
        ($this->seedMessages)(60, $this->base + 1);
        $component = ($this->panel)($this->viewer);

        $loading = $component->call('older', (string) ($this->base + 11))->effects['returns'][0];

        expect($loading['loading'])->toBeTrue()
            ->and($loading['atStart'])->toBeFalse()
            ->and($loading['html'])->toContain('data-message-id="'.($this->base + 1).'"');

        $this->thread->update(['backfilled_at' => now()]);
        $done = $component->call('older', (string) ($this->base + 11))->effects['returns'][0];

        expect($done['loading'])->toBeFalse()
            ->and($done['atStart'])->toBeTrue();
    });
});

it('denies older pages and reconciles after the approval is revoked', function (): void {
    ($this->seedMessages)(2, $this->base + 1);
    $component = ($this->panel)($this->viewer);

    ModDiscordThread::query()->update(['status' => ModDiscordThreadStatus::Revoked]);

    expect($component->call('older', (string) ($this->base + 2))->effects['returns'][0])->toBe(['denied' => true])
        ->and($component->call('reconcile', (string) ($this->base + 2), [])->effects['returns'][0])->toBe(['denied' => true]);
});

it('reconciles deleted, changed and newer messages', function (): void {
    ($this->seedMessages)(3, $this->base + 1);
    DiscordMessage::factory()->create(['id' => 1449152187339276299, 'thread_id' => $this->thread->id, 'author_id' => $this->author->id]);
    $component = ($this->panel)($this->viewer);

    DiscordMessage::query()->whereKey(1449152187339276299)->delete();
    DiscordMessage::query()->whereKey($this->base + 2)->update(['version' => 2, 'content' => 'Edited recoil numbers']);
    ($this->seedMessages)(1, $this->base + 300);

    $result = $component->call('reconcile', '1449152187339276299', [
        '1449152187339276299' => 1,
        (string) ($this->base + 1) => 1,
        (string) ($this->base + 2) => 1,
    ])->effects['returns'][0];

    $changedId = (string) ($this->base + 2);

    expect($result['deleted'])->toBe(['1449152187339276299'])
        ->and(json_encode($result['changed']))->toStartWith('{"'.$changedId.'":')
        ->and($result['changed'])->toHaveCount(1)
        ->and($result['changed'][$changedId])->toContain('Edited recoil numbers')
        ->and($result['newer'])->toContain('data-message-id="'.($this->base + 300).'"');
});

it('asks for a reset on too many newer messages or malformed input', function (): void {
    ($this->seedMessages)(1, $this->base + 1);
    $component = ($this->panel)($this->viewer);
    ($this->seedMessages)(201, $this->base + 2);
    $newest = (string) ($this->base + 202);

    $tooMany = [];
    foreach (range(1, 201) as $offset) {
        $tooMany[(string) ($this->base + $offset)] = 1;
    }

    expect($component->call('reconcile', (string) ($this->base + 1), [])->effects['returns'][0])->toBe(['reset' => true])
        ->and($component->call('reconcile', '12345', [])->effects['returns'][0])->toBe(['reset' => true])
        ->and($component->call('reconcile', $newest, $tooMany)->effects['returns'][0])->toBe(['reset' => true])
        ->and($component->call('reconcile', $newest, ['not-an-id' => 1])->effects['returns'][0])->toBe(['reset' => true])
        ->and($component->call('reconcile', $newest, [$newest => -1])->effects['returns'][0])->toBe(['reset' => true]);
});

it('renders a reply again without its quote once the replied message is deleted', function (): void {
    DiscordMessage::factory()->create(['id' => $this->base + 1, 'thread_id' => $this->thread->id, 'content' => 'Original recoil numbers']);
    DiscordMessage::factory()->create(['id' => $this->base + 2, 'thread_id' => $this->thread->id, 'type' => 19, 'reply_to_id' => $this->base + 1]);
    $component = ($this->panel)($this->viewer);

    DiscordMessage::query()->whereKey($this->base + 1)->delete();

    $targetId = (string) ($this->base + 1);
    $replyId = (string) ($this->base + 2);
    $result = $component->call('reconcile', $replyId, [$targetId => 1, $replyId => 0])->effects['returns'][0];

    expect($result['deleted'])->toBe([$targetId])
        ->and($result['changed'])->toHaveKey($replyId)
        ->and($result['changed'][$replyId])->toContain('Original message was deleted')
        ->not->toContain('Original recoil numbers');
});

it('renders the message after a deleted group head again with its own header', function (): void {
    DiscordMessage::factory()->create([
        'id' => $this->base + 1,
        'thread_id' => $this->thread->id,
        'author_id' => DiscordAuthor::factory()->create(['display_name' => 'Marmot'])->id,
    ]);
    ($this->seedMessages)(2, $this->base + 2);
    $component = ($this->panel)($this->viewer);

    DiscordMessage::query()->whereKey($this->base + 2)->delete();

    $headId = (string) ($this->base + 2);
    $followerId = (string) ($this->base + 3);
    $unchanged = $component->call('reconcile', $followerId, [$headId => 1, $followerId => 1])->effects['returns'][0];
    $forced = $component->call('reconcile', $followerId, [$headId => 1, $followerId => 0])->effects['returns'][0];

    expect($unchanged['deleted'])->toBe([$headId])
        ->and($unchanged['changed'])->toBe([])
        ->and($forced['deleted'])->toBe([$headId])
        ->and($forced['changed'])->toHaveKey($followerId)
        ->and($forced['changed'][$followerId])->toContain('Polar_Fox');
});

it('counts list resets against the older page limit', function (): void {
    ($this->seedMessages)(1, $this->base + 1);
    $component = ($this->panel)($this->viewer);

    $component->call('resetList')->assertSet('listKey', 1);

    foreach (range(1, 29) as $ignored) {
        RateLimiter::hit('discord-panel-older:'.$this->viewer->id, 60);
    }

    $component->call('resetList')->assertSet('listKey', 1);
});

it('rate limits the 31st older page within a minute', function (): void {
    ($this->seedMessages)(2, $this->base + 1);
    $component = ($this->panel)($this->viewer);
    $firstId = (string) ($this->base + 2);

    foreach (range(1, 30) as $ignored) {
        expect($component->call('older', $firstId)->effects['returns'][0])->toHaveKey('html');
    }

    expect($component->call('older', $firstId)->effects['returns'][0])->toBe(['limited' => true]);
});

it('rate limits the 121st reconcile within a minute', function (): void {
    ($this->seedMessages)(1, $this->base + 1);
    $component = ($this->panel)($this->viewer);
    $newestId = (string) ($this->base + 1);

    foreach (range(1, 119) as $ignored) {
        RateLimiter::hit('discord-panel-reconcile:'.$this->viewer->id, 60);
    }

    expect($component->call('reconcile', $newestId, [])->effects['returns'][0])->toHaveKey('newer')
        ->and($component->call('reconcile', $newestId, [])->effects['returns'][0])->toBe(['limited' => true]);
});

it('forbids a user who cannot view the mod', function (): void {
    $this->mod->update(['disabled' => true]);

    ($this->panel)($this->viewer)->assertForbidden();
});
