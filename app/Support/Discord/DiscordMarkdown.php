<?php

declare(strict_types=1);

namespace App\Support\Discord;

use App\Support\Timezone;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Str;

/**
 * Renders the subset of Discord markdown the thread panel shows. Message content is hostile input, so everything that
 * becomes markup is pulled out into placeholders first, the rest is escaped, and only then are the formatting rules
 * applied to the escaped text.
 */
final class DiscordMarkdown
{
    private const array INLINE = [
        '/\*\*\*(?=\S)(.+?)(?<=\S)\*\*\*/s' => '<strong><em>$1</em></strong>',
        '/\*\*(.+?)\*\*/s' => '<strong>$1</strong>',
        '/__(.+?)__/s' => '<u>$1</u>',
        '/\*(?=\S)(.+?)(?<=\S)\*/s' => '<em>$1</em>',
        '/(?<!\w)_(?=\S)(.+?)(?<=\S)_(?!\w)/s' => '<em>$1</em>',
        '/~~(.+?)~~/s' => '<s>$1</s>',
        // Must stay last: its class names contain * and _, which the earlier rules would rewrite.
        '/\|\|(.+?)\|\|/s' => '<span class="rounded bg-gray-700 text-transparent [&_*]:invisible focus:bg-gray-700/40 focus:text-inherit focus:[&_*]:visible" tabindex="0" data-spoiler>$1</span>',
    ];

    /**
     * @var list<string>
     */
    private array $tokens = [];

    /**
     * @param  array<array-key, mixed>  $mentions
     */
    private function __construct(private readonly array $mentions) {}

    /**
     * @param  array<string, string>  $mentions
     */
    public static function toHtml(string $content, array $mentions): string
    {
        return new self($mentions)->render($content);
    }

    /**
     * One line of text for reply previews. Spoilers stay hidden.
     *
     * @param  array<string, string>  $mentions
     */
    public static function toText(string $content, array $mentions): string
    {
        $html = self::toHtml(preg_replace('/\|\|.+?\|\|/s', '(spoiler)', $content) ?? $content, $mentions);
        $html = preg_replace('/<br>|<\/(?:li|h[1-3]|blockquote|pre)>/', ' ', $html) ?? $html;

        return Str::squish(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));
    }

    public static function safeUrl(mixed $url): ?string
    {
        return is_string($url)
            && preg_match('#^https?://[^\s\x00-\x1F\x7F]+\z#i', $url) === 1
            && (string) parse_url($url, PHP_URL_HOST) !== '' ? $url : null;
    }

    public static function emojiUrl(string $id, bool $animated): string
    {
        return 'https://cdn.discordapp.com/emojis/'.$id.'.webp?size=48'.($animated ? '&animated=true' : '');
    }

    private static function trimTrailing(string $url): string
    {
        while (preg_match('/[.,:;!?\'"*_~|)]$/', $url) === 1
            && (! str_ends_with($url, ')') || mb_substr_count($url, ')') > mb_substr_count($url, '('))) {
            $url = mb_substr($url, 0, -1);
        }

        return $url;
    }

    /**
     * @return array{string, string, int}
     */
    private static function classify(string $line, bool $quoted): array
    {
        if (! $quoted && preg_match('/^&gt; (.*)$/', $line, $m) === 1) {
            return ['quote', $m[1], 0];
        }

        if (preg_match('/^(#{1,3}) +(\S.*)$/', $line, $m) === 1) {
            return ['h'.mb_strlen($m[1]), $m[2], 0];
        }

        if (preg_match('/^\s*[-*] +(\S.*)$/', $line, $m) === 1) {
            return ['ul', $m[1], 0];
        }

        if (preg_match('/^\s*(\d{1,9})\. +(\S.*)$/', $line, $m) === 1) {
            return ['ol', $m[2], (int) $m[1]];
        }

        return ['text', $line, 0];
    }

    private function render(string $content): string
    {
        // \x1A delimits placeholders, so it is stripped from the content here and from mention names in mention().
        $text = str_replace("\x1A", '', $content);

        $text = $this->replace('/```(?:[\w+\-.#]*\n)?(.*?)\n?```\n?/s', fn (array $m): string => $this->stash('<pre><code>'.e($m[1]).'</code></pre>'), $text);
        $text = $this->replace('/``(.+?)``|`([^`]+)`/s', fn (array $m): string => $this->stash('<code>'.e($m[1] !== '' ? $m[1] : $m[2]).'</code>'), $text);
        $text = $this->replace('/\\\\([\\\\*_~`|<>#()\[\]:-])/', fn (array $m): string => $this->stash(e($m[1])), $text);
        $text = $this->replace('/<(@!?|@&|#)(\d{17,20})>/', fn (array $m): string => $this->stash(
            '<span class="rounded bg-indigo-500/20 px-0.5 font-medium text-indigo-200">'.e($this->mention($m[1], $m[2])).'</span>'
        ), $text);
        $text = $this->replace('/<(a?):(\w{2,32}):(\d{17,20})>/', fn (array $m): string => $this->stash(
            '<img src="'.e(self::emojiUrl($m[3], $m[1] === 'a')).'" alt=":'.e($m[2]).':" class="inline size-5 align-text-bottom" loading="lazy" referrerpolicy="no-referrer">'
        ), $text);
        $text = $this->replace('/<t:(-?\d{1,10})(?::([tTdDfFR]))?>/', fn (array $m): string => $this->stash($this->timestamp((int) $m[1], $m[2] ?? 'f')), $text);
        $text = $this->replace(
            '/\[([^\[\]\n]+)\]\(<?(https?:\/\/(?:[^\s()<>\x1A]|\([^\s()<>\x1A]*\))+)>?\)/i',
            fn (array $m): string => $this->link($m[2], e($m[1])) ?? $m[0],
            $text,
        );
        $text = $this->replace('/<(https?:\/\/[^\s<>\x1A]+)>|https?:\/\/[^\s<>\x1A]+/i', function (array $m): string {
            if (isset($m[1]) && $m[1] !== '') {
                return $this->link($m[1]) ?? $m[0];
            }

            $url = self::trimTrailing($m[0]);

            return ($this->link($url) ?? $url).mb_substr($m[0], mb_strlen($url));
        }, $text);

        return $this->restore($this->blocks(e($text), quoted: false));
    }

    /**
     * @param  Closure(array<int|string, string>): string  $callback
     */
    private function replace(string $pattern, Closure $callback, string $text): string
    {
        return preg_replace_callback($pattern, $callback, $text) ?? $text;
    }

    private function stash(string $html): string
    {
        $this->tokens[] = $html;

        return "\x1A".(count($this->tokens) - 1)."\x1A";
    }

    private function restore(string $html): string
    {
        return preg_replace_callback('/\x1A(\d+)\x1A/', fn (array $m): string => $this->restore($this->tokens[(int) $m[1]] ?? ''), $html) ?? $html;
    }

    private function link(string $url, ?string $innerHtml = null): ?string
    {
        if (self::safeUrl($url) === null) {
            return null;
        }

        return $this->stash('<a href="'.e($url).'" rel="nofollow noopener" target="_blank">'.($innerHtml ?? e($url)).'</a>');
    }

    private function mention(string $kind, string $id): string
    {
        $name = $this->mentions[$id] ?? null;

        [$prefix, $unknown] = match ($kind) {
            '@&' => ['@', 'unknown-role'],
            '#' => ['#', 'unknown-channel'],
            default => ['@', 'unknown-user'],
        };

        return $prefix.(is_string($name) ? str_replace("\x1A", '', $name) : $unknown);
    }

    private function timestamp(int $seconds, string $style): string
    {
        $utc = CarbonImmutable::createFromTimestampUTC($seconds);
        $local = $utc->setTimezone(Timezone::resolve(auth()->user()?->timezone));

        $text = match ($style) {
            't' => $local->format('g:i A'),
            'T' => $local->format('g:i:s A'),
            'd' => $local->format('n/j/Y'),
            'D' => $local->format('F j, Y'),
            'F' => $local->format('l, F j, Y g:i A'),
            'R' => $local->diffForHumans(),
            default => $local->format('F j, Y g:i A'),
        };

        return '<time datetime="'.$utc->toIso8601String().'" class="rounded bg-white/10 px-1">'.e($text).'</time>';
    }

    /**
     * Groups escaped lines into paragraphs, quotes, headers and lists, then applies the inline rules inside each.
     */
    private function blocks(string $html, bool $quoted): string
    {
        $groups = [];
        $quoteRest = false;

        foreach (explode("\n", $html) as $line) {
            if (! $quoted && ! $quoteRest && str_starts_with($line, '&gt;&gt;&gt; ')) {
                $quoteRest = true;
                $line = mb_substr($line, mb_strlen('&gt;&gt;&gt; '));
            }

            [$type, $body, $start] = $quoteRest ? ['quote', $line, 0] : self::classify($line, $quoted);
            $last = array_key_last($groups);

            if ($last !== null && $groups[$last]['type'] === $type && ! str_starts_with($type, 'h')) {
                $groups[$last]['lines'][] = $body;
            } else {
                $groups[] = ['type' => $type, 'lines' => [$body], 'start' => $start];
            }
        }

        return implode('', array_map(fn (array $group): string => match ($group['type']) {
            'quote' => '<blockquote>'.$this->blocks(implode("\n", $group['lines']), quoted: true).'</blockquote>',
            'ul' => '<ul>'.$this->items($group['lines']).'</ul>',
            'ol' => '<ol start="'.$group['start'].'">'.$this->items($group['lines']).'</ol>',
            'h1', 'h2', 'h3' => '<'.$group['type'].'>'.$this->inline($group['lines'][0]).'</'.$group['type'].'>',
            default => str_replace("\n", '<br>', $this->inline(implode("\n", $group['lines']))),
        }, $groups));
    }

    /**
     * @param  list<string>  $lines
     */
    private function items(array $lines): string
    {
        return implode('', array_map(fn (string $line): string => '<li>'.$this->inline($line).'</li>', $lines));
    }

    private function inline(string $html): string
    {
        foreach (self::INLINE as $pattern => $replacement) {
            $html = preg_replace($pattern, $replacement, $html) ?? $html;
        }

        return $html;
    }
}
