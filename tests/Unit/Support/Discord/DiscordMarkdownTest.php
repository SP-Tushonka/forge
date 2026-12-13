<?php

declare(strict_types=1);

use App\Support\Discord\DiscordMarkdown;

it('escapes raw HTML', function (): void {
    expect(DiscordMarkdown::toHtml('<script>alert(1)</script>', []))
        ->toContain('&lt;script&gt;')
        ->not->toContain('<script');
});

it('does not link a javascript masked link and keeps its text', function (): void {
    $html = DiscordMarkdown::toHtml('[click](javascript:alert(1))', []);

    expect($html)->not->toContain('href="javascript')
        ->and($html)->toContain('click');
});

it('links an https masked link', function (): void {
    expect(DiscordMarkdown::toHtml('[docs](https://example.com)', []))
        ->toBe('<a href="https://example.com" rel="nofollow noopener" target="_blank">docs</a>');
});

it('keeps quote characters in a masked link URL inside the href', function (string $content): void {
    expect(DiscordMarkdown::toHtml($content, []))->not->toMatch('/<[^>]*\sonmouseover=/i');
})->with([
    'with a space' => ['[x](https://a.com/" onmouseover="alert(1))'],
    'without a space' => ['[x](https://a.com/"onmouseover="alert(1))'],
]);

it('refuses a URL that ends in a newline', function (): void {
    expect(DiscordMarkdown::safeUrl("https://example.com/\n"))->toBeNull()
        ->and(DiscordMarkdown::safeUrl('https://example.com/'))->toBe('https://example.com/');
});

it('links a bare URL and encodes its ampersand', function (): void {
    expect(DiscordMarkdown::toHtml('see https://example.com/a?b=1&c=2.', []))
        ->toContain('<a href="https://example.com/a?b=1&amp;c=2" rel="nofollow noopener" target="_blank">https://example.com/a?b=1&amp;c=2</a>.');
});

it('renders bold, italic, underline, strikethrough and spoilers', function (): void {
    $html = DiscordMarkdown::toHtml('**b** *i* __u__ ~~s~~ ||spoiler||', []);

    expect($html)->toContain('<strong>b</strong>')
        ->toContain('<em>i</em>')
        ->toContain('<u>u</u>')
        ->toContain('<s>s</s>')
        ->toMatch('/<span[^>]*data-spoiler[^>]*>spoiler<\/span>/');
});

it('leaves code untouched by formatting', function (): void {
    expect(DiscordMarkdown::toHtml('`**x**`', []))->toBe('<code>**x**</code>')
        ->and(DiscordMarkdown::toHtml("```\n<b>\n```", []))->toBe('<pre><code>&lt;b&gt;</code></pre>')
        ->and(DiscordMarkdown::toHtml("```php\n**x** __y__\n```", []))->toBe('<pre><code>**x** __y__</code></pre>');
});

it('renders quotes, headers and lists at the start of a line only', function (): void {
    expect(DiscordMarkdown::toHtml('> quote', []))->toBe('<blockquote>quote</blockquote>')
        ->and(DiscordMarkdown::toHtml('# Title', []))->toBe('<h1>Title</h1>')
        ->and(DiscordMarkdown::toHtml('a # b', []))->toBe('a # b')
        ->and(DiscordMarkdown::toHtml("- item\n- other", []))->toBe('<ul><li>item</li><li>other</li></ul>');
});

it('renders mentions by name and unknown ones as placeholders', function (): void {
    $mentions = ['1449152187339276299' => 'Fontaine'];

    expect(DiscordMarkdown::toHtml('<@1449152187339276299>', $mentions))->toContain('>@Fontaine</span>')
        ->and(DiscordMarkdown::toHtml('<@1449152187339276300> <@&1449152187339276301> <#1449152187339276302>', $mentions))
        ->toContain('@unknown-user')
        ->toContain('@unknown-role')
        ->toContain('#unknown-channel');
});

it('escapes mention names', function (): void {
    expect(DiscordMarkdown::toHtml('<@1449152187339276299>', ['1449152187339276299' => '<b>x</b>']))
        ->toContain('@&lt;b&gt;x&lt;/b&gt;')
        ->not->toContain('<b>');
});

it('drops placeholder bytes from mention names', function (): void {
    expect(DiscordMarkdown::toHtml('<@1449152187339276299>', ['1449152187339276299' => "\x1A0\x1A"]))
        ->toContain('>@0</span>')
        ->not->toContain("\x1A");
});

it('renders a Discord timestamp as a time element', function (): void {
    expect(DiscordMarkdown::toHtml('<t:1700000000:F>', []))->toContain('<time datetime="2023-11-14T22:13:20+00:00"');
});

it('renders an animated custom emoji from the Discord CDN', function (): void {
    expect(DiscordMarkdown::toHtml('<a:wave:1449152187339276299>', []))
        ->toContain('src="https://cdn.discordapp.com/emojis/1449152187339276299.webp?size=48&amp;animated=true"')
        ->toContain('alt=":wave:"');
});
