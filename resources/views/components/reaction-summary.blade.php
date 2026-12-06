@blaze

{{-- Read-only reaction figure for summarised surfaces such as mod cards. Reacting happens on the detail page only, so
     there is deliberately nothing interactive here: that is what lets this sit inside the card's anchor alongside the
     download and endorsement counts, rather than floating outside the card. --}}
@props(['reactableId', 'counts' => [], 'whitelist' => null])

@php
    $emoji = $whitelist ?? collect();

    // Ordered by count, so the representative glyph is whichever emoji people used most. Ties fall back to the
    // whitelist's own display order, which is already the collection's order.
    $used = $emoji
        ->filter(fn($item) => ($counts[$item->id] ?? 0) > 0)
        ->sortByDesc(fn($item) => $counts[$item->id])
        ->values();

    $total = $used->sum(fn($item) => $counts[$item->id]);
    $top = $used->first();

    // Plain-text equivalent of the hover panel. Carried on aria-label rather than title: title would render a second,
    // native browser tooltip on top of the styled one.
    $breakdown = $used->map(fn($item) => Number::format($counts[$item->id]) . ' ' . $item->label)->implode(', ');
@endphp

@if ($top !== null)
    {{-- A top-layer popover, so the overflow-hidden cards cannot clip it. Flux marks the panel aria-hidden: the same
         information is on the trigger's aria-label. --}}
    <flux:tooltip>
        <div
            class="flex items-center gap-1"
            {{-- role="img" makes the aria-label authoritative for the whole figure; on a bare div the label would not
                 be reliably announced. --}}
            role="img"
            aria-label="{{ Number::format($total) }} {{ __(Str::plural('Reaction', $total)) }}: {{ $breakdown }}"
            data-test="reaction-summary-{{ $reactableId }}"
        >
            <span class="pt-0.5">{{ Number::format($total) }}</span>

            <img
                src="{{ $top->image_url }}"
                alt="{{ $top->alt_text }}"
                class="size-5"
                loading="lazy"
            />
        </div>

        {{-- No display utility on the content itself: it would override the UA's hidden-popover display:none. --}}
        <flux:tooltip.content
            class="space-y-1 text-left"
            data-test="reaction-breakdown-{{ $reactableId }}"
        >
            @foreach ($used as $item)
                <div class="flex items-center gap-1.5">
                    <img
                        src="{{ $item->image_url }}"
                        alt="{{ $item->alt_text }}"
                        class="size-4"
                        loading="lazy"
                    />
                    <span class="tabular-nums">{{ Number::format($counts[$item->id]) }}</span>
                    <span class="text-zinc-400">{{ $item->label }}</span>
                </div>
            @endforeach
        </flux:tooltip.content>
    </flux:tooltip>
@endif
