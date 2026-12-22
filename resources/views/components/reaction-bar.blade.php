@blaze

@props(['reactableType', 'reactableId', 'counts' => [], 'mine' => [], 'whitelist' => null, 'canReact' => false])

@php
    $emoji = $whitelist ?? collect();
@endphp

<div
    class="flex flex-wrap items-center gap-1.5"
    data-test="reaction-bar-{{ $reactableType }}-{{ $reactableId }}"
>
    <x-reaction-chips
        :reactable-type="$reactableType"
        :reactable-id="$reactableId"
        :counts="$counts"
        :mine="$mine"
        :whitelist="$emoji"
        :can-react="$canReact"
    />

    {{-- A plain Alpine popover rather than flux:dropdown: flux:menu expects flux:menu.item children and imposes its
         own single-column layout, which fights a wrapping emoji grid. Keeping the markup here also guarantees it stays
         inside the Livewire component root, so wire:click binds. --}}
    @if ($canReact && $emoji->isNotEmpty())
        <div
            class="relative"
            x-data="{ open: false }"
            x-on:keydown.escape.window="open = false"
        >
            <button
                type="button"
                x-on:click="open = !open"
                class="pointer-coarse:p-1.5 flex items-center rounded-full border border-gray-600 bg-gray-800 p-1 text-gray-300 transition hover:border-cyan-500 hover:bg-gray-700 hover:text-cyan-300"
                data-test="reaction-add-{{ $reactableId }}"
                aria-label="{{ __('Add a reaction') }}"
                :aria-expanded="open"
            >
                <flux:icon.face-smile class="size-5" />
            </button>

            <x-reaction-picker
                :reactable-type="$reactableType"
                :reactable-id="$reactableId"
                :mine="$mine"
                :whitelist="$emoji"
            />
        </div>
    @endif
</div>
