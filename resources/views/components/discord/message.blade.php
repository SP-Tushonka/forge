@props(['message', 'previous' => null, 'ownerIds' => [], 'timezone', 'historyLoading' => false])

@php
    $author = $message->author;
    $name = $author?->display_name ?? __('Unknown user');
    $avatar = \App\Support\Discord\DiscordMarkdown::safeUrl($author?->avatar);
    $nameStyle = $author?->nameStyle();
    $roleIcon = \App\Support\Discord\DiscordMarkdown::safeUrl($author?->role_icon);
    $roleIcon = str_starts_with((string) $roleIcon, 'https://') ? $roleIcon : null;
    $local = $message->created_at->setTimezone($timezone);
    $newDay =
        $previous === null || $previous->created_at->setTimezone($timezone)->toDateString() !== $local->toDateString();
    $grouped =
        !$newDay &&
        $previous->author_id === $message->author_id &&
        $message->reply_to_id === null &&
        $previous->created_at->diffInSeconds($message->created_at, true) <= 7 * 60;
    $reply = $message->replyTo;
@endphp

<div
    data-message-id="{{ $message->id }}"
    data-version="{{ $message->version }}"
    @if ($message->reply_to_id !== null) data-reply-to="{{ $message->reply_to_id }}" @endif
    @class(['mt-0.5' => $grouped, 'mt-3' => !$grouped])
>
    @if ($newDay)
        <div class="my-3 flex items-center gap-2 text-xs font-semibold text-gray-500">
            <span class="h-px flex-1 bg-gray-800"></span>
            <time datetime="{{ $local->toDateString() }}">{{ $local->format('F j, Y') }}</time>
            <span class="h-px flex-1 bg-gray-800"></span>
        </div>
    @endif

    @if ($message->reply_to_id !== null)
        <div class="mb-0.5 flex min-w-0 items-center gap-1 pl-10 text-xs text-gray-400">
            <flux:icon.arrow-turn-down-right
                variant="micro"
                class="size-3.5 shrink-0"
            />
            @if ($reply)
                <span
                    class="shrink-0 font-semibold text-gray-300"
                    @if ($reply->author?->nameStyle()) style="{{ $reply->author->nameStyle() }}" @endif
                >{{ $reply->author?->display_name ?? __('Unknown user') }}</span>
                <span
                    class="truncate">{{ Str::limit(\App\Support\Discord\DiscordMarkdown::toText($reply->content, $reply->mentions ?? []), 100) }}</span>
            @else
                {{-- During the first backfill the quoted message may only be further back in the history. --}}
                <span
                    class="italic">{{ $historyLoading ? __('Original message loading...') : __('Original message was deleted') }}</span>
            @endif
        </div>
    @endif

    <div class="flex gap-2">
        @if ($grouped)
            <div class="w-8 shrink-0"></div>
        @elseif ($avatar)
            <img
                src="{{ $avatar }}"
                alt=""
                loading="lazy"
                referrerpolicy="no-referrer"
                class="size-8 shrink-0 rounded-full"
            >
        @else
            <flux:avatar
                circle
                size="sm"
                :name="$name"
                color="auto"
                color:seed="{{ $message->author_id }}"
                class="shrink-0"
            />
        @endif

        <div class="min-w-0 flex-1">
            @unless ($grouped)
                <div class="flex flex-wrap items-center gap-x-1.5">
                    <span
                        class="text-sm font-semibold text-gray-100"
                        @if ($nameStyle) style="{{ $nameStyle }}" @endif
                    >{{ $name }}</span>
                    @if ($roleIcon || $author?->role_icon_emoji)
                        <flux:tooltip>
                            @if ($roleIcon)
                                <img
                                    src="{{ $roleIcon }}"
                                    alt="{{ $author->role_icon_name }}"
                                    loading="lazy"
                                    referrerpolicy="no-referrer"
                                    class="size-4"
                                >
                            @else
                                <span class="text-sm leading-4">{{ $author->role_icon_emoji }}</span>
                            @endif
                            <flux:tooltip.content>{{ $author->role_icon_name }}</flux:tooltip.content>
                        </flux:tooltip>
                    @endif
                    @if (in_array($message->author_id, $ownerIds, true))
                        <span
                            class="rounded bg-cyan-700 px-1.5 text-[11px] font-medium leading-4 text-cyan-50">{{ __('Mod author') }}</span>
                    @endif
                    @if ($author?->is_bot)
                        <span
                            class="rounded bg-indigo-600 px-1.5 text-[11px] font-medium leading-4 text-indigo-50">{{ __('Bot') }}</span>
                    @endif
                    <flux:tooltip>
                        <time
                            datetime="{{ $message->created_at->toIso8601String() }}"
                            class="text-xs text-gray-500"
                        >{{ $local->format('g:i A') }}</time>
                        <flux:tooltip.content>{{ $local->format('l, F j, Y \a\t g:i A T') }}</flux:tooltip.content>
                    </flux:tooltip>
                </div>
            @endunless

            @if (!in_array($message->type, [0, 19, 20, 23], true))
                <p class="text-sm italic text-gray-400">
                    {{ __("This message can't be shown here.") }}
                    <a
                        href="{{ $message->url() }}"
                        target="_blank"
                        rel="nofollow noopener"
                        class="not-italic text-cyan-400 hover:underline"
                    >{{ __('Open in Discord') }}</a>
                </p>
            @else
                @if ($message->content !== '')
                    <div class="user-markdown-message wrap-anywhere text-sm text-gray-200 [&_a]:text-cyan-400">
                        {!! \App\Support\Discord\DiscordMarkdown::toHtml($message->content, $message->mentions ?? []) !!}
                    </div>
                @endif

                @foreach ($message->attachments ?? [] as $attachment)
                    @php
                        $url = \App\Support\Discord\DiscordMarkdown::safeUrl($attachment['url'] ?? null);
                        $filename = (string) ($attachment['filename'] ?? '');
                    @endphp
                    @continue($url === null)
                    @if (str_starts_with((string) ($attachment['content_type'] ?? ''), 'image/'))
                        <a
                            href="{{ $url }}"
                            target="_blank"
                            rel="nofollow noopener"
                            class="relative mt-2 block w-fit max-w-full overflow-hidden rounded-lg border border-gray-800"
                        >
                            <img
                                src="{{ $url }}"
                                alt="{{ $filename }}"
                                loading="lazy"
                                referrerpolicy="no-referrer"
                                @if (($attachment['width'] ?? null) && ($attachment['height'] ?? null)) width="{{ (int) $attachment['width'] }}"
                                    height="{{ (int) $attachment['height'] }}" @endif
                                class="h-auto max-h-72 w-auto max-w-full object-contain"
                            >
                            <span
                                class="absolute bottom-2 left-2 rounded bg-gray-950/80 px-1.5 py-0.5 text-xs text-gray-200"
                            >{{ $filename }}</span>
                        </a>
                    @else
                        <a
                            href="{{ $url }}"
                            target="_blank"
                            rel="nofollow noopener"
                            class="mt-2 flex w-fit max-w-full items-center gap-2 rounded-lg border border-gray-800 bg-gray-900 px-3 py-2 text-sm"
                        >
                            <flux:icon.paper-clip
                                variant="micro"
                                class="size-4 shrink-0 text-gray-400"
                            />
                            <span class="truncate text-cyan-400 hover:underline">{{ $filename }}</span>
                            <span
                                class="shrink-0 text-xs text-gray-500">{{ Number::fileSize((int) ($attachment['size'] ?? 0)) }}</span>
                        </a>
                    @endif
                @endforeach

                @foreach ($message->embeds ?? [] as $embed)
                    @php
                        $title = is_string($embed['title'] ?? null) ? $embed['title'] : '';
                        $titleUrl = \App\Support\Discord\DiscordMarkdown::safeUrl($embed['url'] ?? null);
                        $description = is_string($embed['description'] ?? null) ? $embed['description'] : '';
                        $image =
                            \App\Support\Discord\DiscordMarkdown::safeUrl($embed['image'] ?? null) ??
                            \App\Support\Discord\DiscordMarkdown::safeUrl($embed['thumbnail'] ?? null);
                        $authorName = is_string($embed['author_name'] ?? null) ? $embed['author_name'] : '';
                        $fields = array_filter(
                            array_map(
                                fn(mixed $field): array => [
                                    'name' => is_string($field['name'] ?? null) ? $field['name'] : '',
                                    'value' => is_string($field['value'] ?? null) ? $field['value'] : '',
                                ],
                                is_array($embed['fields'] ?? null) ? $embed['fields'] : [],
                            ),
                            fn(array $field): bool => $field['name'] !== '' || $field['value'] !== '',
                        );
                    @endphp
                    @continue($authorName === '' && $title === '' && $description === '' && $image === null && $fields === [])
                    <div
                        class="mt-2 max-w-md rounded border-l-4 border-gray-600 bg-gray-900 p-3"
                        @if (is_int($embed['color'] ?? null)) style="border-left-color: {{ sprintf('#%06x', $embed['color'] & 0xffffff) }}" @endif
                    >
                        @if ($authorName !== '')
                            <p class="mb-1 text-xs font-semibold text-gray-200">{{ $authorName }}</p>
                        @endif
                        @if ($title !== '' && $titleUrl)
                            <a
                                href="{{ $titleUrl }}"
                                target="_blank"
                                rel="nofollow noopener"
                                class="text-sm font-semibold text-cyan-400 hover:underline"
                            >{{ $title }}</a>
                        @elseif ($title !== '')
                            <p class="text-sm font-semibold text-gray-100">{{ $title }}</p>
                        @endif
                        @if ($description !== '')
                            <div
                                class="user-markdown-message wrap-anywhere mt-1 text-sm text-gray-300 [&_a]:text-cyan-400">
                                {!! \App\Support\Discord\DiscordMarkdown::toHtml($description, $message->mentions ?? []) !!}
                            </div>
                        @endif
                        @foreach ($fields as $field)
                            <div class="wrap-anywhere mt-2 text-sm">
                                @if ($field['name'] !== '')
                                    <div class="user-markdown-message font-semibold text-gray-100">
                                        {!! \App\Support\Discord\DiscordMarkdown::toHtml($field['name'], $message->mentions ?? []) !!}
                                    </div>
                                @endif
                                @if ($field['value'] !== '')
                                    <div class="user-markdown-message text-gray-300 [&_a]:text-cyan-400">
                                        {!! \App\Support\Discord\DiscordMarkdown::toHtml($field['value'], $message->mentions ?? []) !!}
                                    </div>
                                @endif
                            </div>
                        @endforeach
                        @if ($image)
                            <img
                                src="{{ $image }}"
                                alt=""
                                loading="lazy"
                                referrerpolicy="no-referrer"
                                class="mt-2 max-h-60 max-w-full rounded"
                            >
                        @endif
                    </div>
                @endforeach
            @endif

            @if ($message->reactions)
                <div class="mt-1.5 flex flex-wrap gap-1">
                    @foreach ($message->reactions as $reaction)
                        @php($emojiId = \App\Support\Discord\Snowflake::parse($reaction['emoji_id'] ?? null))
                        <span
                            class="inline-flex items-center gap-1 rounded-md border border-gray-700 bg-gray-800/60 px-1.5 py-0.5 text-xs text-gray-300"
                        >
                            @if ($emojiId !== null)
                                <img
                                    src="{{ \App\Support\Discord\DiscordMarkdown::emojiUrl((string) $emojiId, (bool) ($reaction['animated'] ?? false)) }}"
                                    alt=":{{ $reaction['name'] ?? '' }}:"
                                    loading="lazy"
                                    referrerpolicy="no-referrer"
                                    class="size-4"
                                >
                            @else
                                <span>{{ $reaction['emoji'] ?? '' }}</span>
                            @endif
                            {{ (int) ($reaction['count'] ?? 0) }}
                        </span>
                    @endforeach
                </div>
            @endif
        </div>
    </div>
</div>
