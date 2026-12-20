@blaze

@props(['reactableType', 'reactableId', 'mine' => [], 'whitelist'])

{{-- Needs an enclosing Alpine scope that owns `open`. --}}
<div
    x-show="open"
    x-cloak
    x-transition.opacity.duration.100ms
    x-on:click.outside="open = false"
    data-test="reaction-picker-{{ $reactableId }}"
    {{-- w-max, not a fixed width: the whitelist is staff-editable, so a fixed panel either leaves dead
         space or orphans the last emoji onto its own row. The cap is 20rem (roughly ten per row) on wide
         screens, and on phones the viewport minus room for the page and avatar gutters, so a long
         whitelist wraps instead of running off the right edge. --}}
    {{ $attributes->class('absolute left-0 top-full z-30 mt-1 flex w-max max-w-[min(20rem,calc(100vw-7rem))] flex-wrap gap-1 rounded-lg border border-gray-700 bg-gray-900 p-2 shadow-lg shadow-gray-950') }}
>
    @foreach ($whitelist as $item)
        <button
            type="button"
            wire:click="toggleReaction('{{ $reactableType }}', {{ $reactableId }}, {{ $item->id }})"
            x-on:click="open = false"
            @class([
                'pointer-coarse:p-1.5 rounded p-1 transition hover:bg-gray-700',
                'bg-cyan-950/60' => in_array($item->id, $mine, true),
            ])
            aria-label="{{ $item->label }}"
            data-test="reaction-pick-{{ $reactableId }}-{{ $item->shortcode }}"
        >
            <img
                src="{{ $item->image_url }}"
                alt="{{ $item->alt_text }}"
                class="size-6"
                loading="lazy"
            />
        </button>
    @endforeach

    {{ $slot }}
</div>
