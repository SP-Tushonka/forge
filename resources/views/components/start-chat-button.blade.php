<flux:button
    :href="route('chat.start', $user)"
    variant="outline"
    :size="$size"
    class="whitespace-nowrap"
    aria-label="{{ __('Chat') }}"
>
    <div class="flex items-center">
        <flux:icon.chat-bubble-left-ellipsis
            variant="outline"
            @class([
                'size-3' => $size === 'xs',
                'size-4' => $size !== 'xs',
                'sm:mr-1.5',
            ])
        />
        <span class="max-sm:hidden">{{ __('Chat') }}</span>
    </div>
</flux:button>
