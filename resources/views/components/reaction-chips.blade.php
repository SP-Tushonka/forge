@blaze

@props(['reactableType', 'reactableId', 'counts' => [], 'mine' => [], 'whitelist' => null, 'canReact' => false])

@php
    $active = ($whitelist ?? collect())->filter(fn($item) => ($counts[$item->id] ?? 0) > 0);
@endphp

@foreach ($active as $item)
    <button
        type="button"
        @class([
            'pointer-coarse:py-1 flex items-center gap-1 rounded-full border px-2 py-0.5 transition',
            'border-cyan-500 bg-cyan-950/40 text-cyan-300' => in_array(
                $item->id,
                $mine,
                true),
            'border-gray-700 text-gray-300' => !in_array($item->id, $mine, true),
            'hover:border-cyan-600' => $canReact,
            'cursor-default' => !$canReact,
        ])
        aria-label="{{ $item->label }}"
        data-test="reaction-chip-{{ $reactableId }}-{{ $item->shortcode }}"
        @if ($canReact) wire:click="toggleReaction('{{ $reactableType }}', {{ $reactableId }}, {{ $item->id }})"
            wire:loading.attr="disabled"
        @else
            disabled @endif
    >
        <img
            src="{{ $item->image_url }}"
            alt="{{ $item->alt_text }}"
            class="size-5"
            loading="lazy"
        />
        <span class="text-xs tabular-nums">{{ $counts[$item->id] }}</span>
    </button>
@endforeach
