@props(['text'])

{{-- Hover alone never opens on a phone, so a tap has to work too. --}}
<flux:tooltip
    toggleable
    hover
    class="-my-1 align-middle"
>
    <button
        type="button"
        class="text-gray-500 hover:text-gray-300"
        aria-label="{{ __('More information') }}"
    >
        <flux:icon.information-circle variant="micro" />
    </button>
    <flux:tooltip.content class="max-w-xs text-left normal-case tracking-normal">{{ $text }}
    </flux:tooltip.content>
</flux:tooltip>
