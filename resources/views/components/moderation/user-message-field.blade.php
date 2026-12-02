@props(['model'])

<flux:textarea
    wire:model="{{ $model }}"
    label="{{ __('User Message') }}"
    badge="Required"
    description="{{ __('Sent to the user as a message from Moderator.') }}"
    rows="3"
/>
