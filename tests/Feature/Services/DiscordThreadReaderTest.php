<?php

declare(strict_types=1);

use App\Models\DiscordAuthor;
use App\Models\DiscordMessage;
use App\Models\DiscordThread;
use App\Models\Mod;
use App\Models\OAuthConnection;
use App\Support\Discord\DiscordThreadReader;
use Illuminate\Database\Eloquent\Factories\Sequence;

beforeEach(function (): void {
    config(['discord-panel.enabled' => true, 'discord-panel.guild_id' => '1000000000000000001']);
    $this->base = 1449152187339276100;
    $this->reader = resolve(DiscordThreadReader::class);
    $this->thread = DiscordThread::factory()->create(['id' => $this->base - 50]);
    $this->author = DiscordAuthor::factory()->create();
    $this->mod = Mod::factory()->create();

    $this->seedMessages = fn (int $count, int $firstId): mixed => DiscordMessage::factory()
        ->count($count)
        ->sequence(fn (Sequence $sequence): array => ['id' => $firstId + $sequence->index])
        ->create(['thread_id' => $this->thread->id, 'author_id' => $this->author->id]);

    $this->renderOne = fn (DiscordMessage $message): string => $this->reader->render(
        $this->reader->latest($this->thread)->where('id', $message->id)->values(),
        $this->mod,
        $this->thread,
        null,
        false,
    );
});

it('returns the newest page oldest first', function (): void {
    ($this->seedMessages)(51, $this->base + 1);
    DiscordMessage::factory()->create(['id' => $this->base + 500]);

    $messages = $this->reader->latest($this->thread);

    expect($messages->pluck('id')->all())->toBe(range($this->base + 2, $this->base + 51))
        ->and($messages->first()->relationLoaded('author'))->toBeTrue()
        ->and($messages->first()->relationLoaded('replyTo'))->toBeTrue();
});

it('returns the page before an ID, and fewer at the start of the thread', function (): void {
    ($this->seedMessages)(51, $this->base + 1);

    expect($this->reader->before($this->thread, $this->base + 51)->pluck('id')->all())->toBe(range($this->base + 1, $this->base + 50))
        ->and($this->reader->before($this->thread, $this->base + 2)->pluck('id')->all())->toBe([$this->base + 1]);
});

it('reconciles changed, deleted and newer messages', function (): void {
    ($this->seedMessages)(2, $this->base + 1);
    DiscordMessage::query()->whereKey($this->base + 2)->update(['version' => 2]);
    ($this->seedMessages)(2, $this->base + 10);

    $result = $this->reader->reconcile($this->thread, $this->base + 2, [
        $this->base + 1 => 1,
        $this->base + 2 => 1,
        1449152187339276299 => 1,
    ]);

    expect($result->reset)->toBeFalse()
        ->and($result->changed->pluck('id')->all())->toBe([$this->base + 2])
        ->and($result->deletedIds)->toBe(['1449152187339276299'])
        ->and($result->newer->pluck('id')->all())->toBe([$this->base + 10, $this->base + 11]);
});

it('asks for a reset when more than 200 messages are newer', function (): void {
    ($this->seedMessages)(200, $this->base + 1);

    $result = $this->reader->reconcile($this->thread, $this->base, []);
    expect($result->reset)->toBeFalse()
        ->and($result->newer)->toHaveCount(200);

    ($this->seedMessages)(1, $this->base + 201);

    expect($this->reader->reconcile($this->thread, $this->base, [])->reset)->toBeTrue();
});

it('renders the message ID and version as exact strings', function (): void {
    DiscordMessage::factory()->create([
        'id' => 1449152187339276299,
        'thread_id' => $this->thread->id,
        'version' => 3,
    ]);

    $html = $this->reader->render($this->reader->latest($this->thread), $this->mod, $this->thread, null, false);

    expect($html)->toContain('data-message-id="1449152187339276299"')
        ->toContain('data-version="3"');
});

it('shows a reply to a deleted message as deleted', function (): void {
    $reply = DiscordMessage::factory()->create([
        'thread_id' => $this->thread->id,
        'reply_to_id' => $this->base + 999,
    ]);

    expect(($this->renderOne)($reply))->toContain('Original message was deleted');
});

it('does not preview a replied message stored in another thread', function (): void {
    $elsewhere = DiscordMessage::factory()->create(['id' => $this->base + 700, 'content' => 'other thread text']);
    $reply = DiscordMessage::factory()->create([
        'thread_id' => $this->thread->id,
        'reply_to_id' => $elsewhere->id,
    ]);

    expect(($this->renderOne)($reply))->toContain('Original message was deleted')
        ->not->toContain('other thread text');
});

it('leaves a javascript embed title unlinked and escapes the embed description', function (): void {
    $message = DiscordMessage::factory()->create([
        'thread_id' => $this->thread->id,
        'embeds' => [[
            'title' => 'Docs',
            'url' => 'javascript:alert(1)',
            'description' => '<script>alert(1)</script>',
            'color' => null,
            'author_name' => null,
            'image' => null,
            'thumbnail' => null,
            'fields' => [],
        ]],
    ]);

    $html = ($this->renderOne)($message);

    expect($html)->toMatch('/<p[^>]*>Docs<\/p>/')
        ->not->toContain('href="javascript')
        ->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->not->toContain('<script');
});

it('previews the replied message in at most 100 characters', function (): void {
    $original = DiscordMessage::factory()->create([
        'id' => $this->base + 1,
        'thread_id' => $this->thread->id,
        'author_id' => DiscordAuthor::factory()->create(['display_name' => 'Polar_Fox'])->id,
        'content' => str_repeat('a', 90).' '.str_repeat('b', 60),
    ]);
    $reply = DiscordMessage::factory()->create([
        'id' => $this->base + 2,
        'thread_id' => $this->thread->id,
        'reply_to_id' => $original->id,
    ]);

    $html = ($this->renderOne)($reply);

    expect($html)->toContain('Polar_Fox')
        ->toContain('data-reply-to="'.$original->id.'"')
        ->toContain(str_repeat('a', 90))
        ->not->toContain(str_repeat('b', 60))
        ->not->toContain('Original message was deleted');
});

it('shows a deleted starter message at the start of the thread', function (): void {
    $this->thread->update(['has_starter_message' => true]);
    ($this->seedMessages)(2, $this->base + 1);
    $messages = $this->reader->latest($this->thread);

    $atStart = $this->reader->render($messages, $this->mod, $this->thread, null, true);
    $midThread = $this->reader->render($messages, $this->mod, $this->thread, null, false);

    expect(str($atStart)->before('data-message-id')->toString())->toContain('Original message was deleted')
        ->and($midThread)->not->toContain('Original message was deleted');
});

it("gives the mod author badge for any of the owner's Discord connections, and no staff badge", function (): void {
    OAuthConnection::factory()->for($this->mod->owner)->create(['provider' => 'discord', 'provider_id' => '1449152187339276310']);
    OAuthConnection::factory()->for($this->mod->owner)->create(['provider' => 'discord', 'provider_id' => '1449152187339276311']);
    $owner = DiscordAuthor::factory()->create(['id' => 1449152187339276311]);
    $other = DiscordAuthor::factory()->create();

    $byOwner = DiscordMessage::factory()->create(['id' => $this->base + 1, 'thread_id' => $this->thread->id, 'author_id' => $owner->id]);
    $byOther = DiscordMessage::factory()->create(['id' => $this->base + 2, 'thread_id' => $this->thread->id, 'author_id' => $other->id]);

    expect(($this->renderOne)($byOwner))->toContain('Mod author')->not->toContain('Staff')
        ->and(($this->renderOne)($byOther))->not->toContain('Mod author')->not->toContain('Staff');
});

it('renders a two-colour role name as a gradient in the header and in the reply preview', function (): void {
    $gradient = 'linear-gradient(90deg, #a60f3c, #ff7b50)';
    $styled = DiscordAuthor::factory()->create(['color' => 0xA60F3C, 'color_secondary' => 0xFF7B50]);
    $original = DiscordMessage::factory()->create(['id' => $this->base + 1, 'thread_id' => $this->thread->id, 'author_id' => $styled->id]);
    $reply = DiscordMessage::factory()->create([
        'id' => $this->base + 2,
        'thread_id' => $this->thread->id,
        'author_id' => $this->author->id,
        'reply_to_id' => $original->id,
    ]);

    expect(($this->renderOne)($original))->toContain($gradient)
        ->and(($this->renderOne)($reply))->toContain($gradient)->not->toContain('Staff');
});

it('renders an image role icon with its role name', function (): void {
    $author = DiscordAuthor::factory()->create([
        'role_icon' => 'https://cdn.discordapp.com/role-icons/1/abc.png',
        'role_icon_name' => 'Senior Moderator',
    ]);
    $message = DiscordMessage::factory()->create(['thread_id' => $this->thread->id, 'author_id' => $author->id]);

    expect(($this->renderOne)($message))->toContain('src="https://cdn.discordapp.com/role-icons/1/abc.png"')
        ->toContain('Senior Moderator');
});

it('renders an emoji role icon as text', function (): void {
    $author = DiscordAuthor::factory()->create(['role_icon_emoji' => '🛠️', 'role_icon_name' => 'Developer']);
    $message = DiscordMessage::factory()->create(['thread_id' => $this->thread->id, 'author_id' => $author->id]);

    expect(($this->renderOne)($message))->toContain('🛠️')
        ->toContain('Developer')
        ->not->toContain('role-icons');
});

it('does not render a role icon that is not https', function (): void {
    $author = DiscordAuthor::factory()->create(['role_icon' => 'http://evil.test/x.png', 'role_icon_name' => 'Senior Moderator']);
    $message = DiscordMessage::factory()->create(['thread_id' => $this->thread->id, 'author_id' => $author->id]);

    expect(($this->renderOne)($message))->not->toContain('evil.test');
});

it('shows a fallback with a Discord link for types it cannot render', function (): void {
    $message = DiscordMessage::factory()->create(['thread_id' => $this->thread->id, 'type' => 255, 'content' => 'poll body']);

    expect(($this->renderOne)($message))->toContain(e("This message can't be shown here."))
        ->toContain('href="'.e($message->url()).'"')
        ->toContain('Open in Discord')
        ->not->toContain('poll body');
});

it('renders slash command replies like ordinary messages', function (int $type): void {
    $message = DiscordMessage::factory()->create(['thread_id' => $this->thread->id, 'type' => $type, 'content' => 'Command output']);

    expect(($this->renderOne)($message))->toContain('Command output')
        ->not->toContain(e("This message can't be shown here."));
})->with([20, 23]);

it('groups a same-author follow-up under a reply', function (): void {
    $replier = DiscordAuthor::factory()->create();
    DiscordMessage::factory()->create(['id' => $this->base + 1, 'thread_id' => $this->thread->id, 'author_id' => $this->author->id]);
    DiscordMessage::factory()->create(['id' => $this->base + 2, 'thread_id' => $this->thread->id, 'author_id' => $replier->id, 'type' => 19, 'reply_to_id' => $this->base + 1]);
    DiscordMessage::factory()->create(['id' => $this->base + 3, 'thread_id' => $this->thread->id, 'author_id' => $replier->id]);

    $html = $this->reader->render($this->reader->latest($this->thread), $this->mod, $this->thread, null, false);

    expect($html)->toMatch('/data-message-id="'.($this->base + 2).'"[^>]*class="mt-3"/')
        ->toMatch('/data-message-id="'.($this->base + 3).'"[^>]*class="mt-0\.5"/');
});

it('renders an embed that has only an author and fields, escaped', function (): void {
    $message = DiscordMessage::factory()->create([
        'thread_id' => $this->thread->id,
        'content' => '',
        'embeds' => [[
            'title' => null,
            'url' => null,
            'description' => null,
            'color' => null,
            'author_name' => 'Release <b>bot</b>',
            'image' => null,
            'thumbnail' => null,
            'fields' => [['name' => 'Version', 'value' => '**1.6.4** <script>alert(1)</script>']],
        ]],
    ]);

    expect(($this->renderOne)($message))->toContain('Release &lt;b&gt;bot&lt;/b&gt;')
        ->toContain('Version')
        ->toContain('<strong>1.6.4</strong>')
        ->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->not->toContain('<b>bot')
        ->not->toContain('<script');
});

it('renders image attachments lazily without a referrer', function (): void {
    $message = DiscordMessage::factory()->create([
        'thread_id' => $this->thread->id,
        'attachments' => [[
            'id' => '1449152187339276320',
            'filename' => 'm4_recoil_build.png',
            'url' => 'https://cdn.discordapp.com/attachments/1/2/m4_recoil_build.png?ex=1',
            'content_type' => 'image/png',
            'size' => 1024,
            'width' => 640,
            'height' => 360,
        ]],
    ]);

    preg_match('/<img[^>]*m4_recoil_build[^>]*>/', ($this->renderOne)($message), $match);

    expect($match[0] ?? '')->toContain('loading="lazy"')
        ->toContain('referrerpolicy="no-referrer"');
});

it('escapes HTML in message content', function (): void {
    $message = DiscordMessage::factory()->create(['thread_id' => $this->thread->id, 'content' => '<img src=x onerror=alert(1)>']);

    expect(($this->renderOne)($message))->toContain('&lt;img src=x onerror=alert(1)&gt;')
        ->not->toContain('<img src=x');
});
