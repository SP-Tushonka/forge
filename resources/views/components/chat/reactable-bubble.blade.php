@blaze

@props(['message', 'mine' => [], 'whitelist', 'canReact' => false])

@if ($canReact && $whitelist->isNotEmpty())
    <div
        class="group relative"
        x-data="reactionLongPress({ bounds: '#messages-container' })"
        x-on:pointerdown="press($event)"
        x-on:pointerdown.outside="open = false"
        x-on:pointermove="move($event)"
        x-on:pointerup="release()"
        x-on:pointercancel="release()"
        x-on:contextmenu="menu($event)"
        x-on:click.capture="swallowClick($event)"
        x-on:keydown.escape.window="open = false"
        data-test="reactable-bubble-{{ $message->id }}"
    >
        {{-- Holding the bubble opens the picker on touch screens, so it can't also start a text selection there.
             Links get the callout back, since a hold on a link is left to the phone's own link menu. --}}
        <div
            x-ref="bubble"
            class="pointer-coarse:select-none pointer-coarse:[-webkit-touch-callout:none] pointer-coarse:[&_a]:[-webkit-touch-callout:default]"
        >{{ $slot }}</div>

        {{-- Padding, not margin, so the pointer stays inside the group on its way from the bubble to the button. --}}
        <div class="pointer-coarse:hidden absolute inset-y-0 left-full flex items-center pl-1">
            <button
                type="button"
                x-on:click="toggleFrom($el)"
                class="flex items-center rounded-full border border-gray-600 bg-gray-800 p-1 text-gray-300 opacity-0 transition hover:border-cyan-500 hover:bg-gray-700 hover:text-cyan-300 focus-visible:opacity-100 group-hover:opacity-100"
                :class="open && 'opacity-100!'"
                data-test="reaction-add-{{ $message->id }}"
                aria-label="{{ __('Add a reaction') }}"
                :aria-expanded="open"
            >
                <flux:icon.face-smile class="size-5" />
            </button>
        </div>

        <x-reaction-picker
            reactable-type="message"
            :reactable-id="$message->id"
            :mine="$mine"
            :whitelist="$whitelist"
            x-ref="picker"
            x-bind:style="position"
        >
            <button
                type="button"
                class="pointer-coarse:flex hidden basis-full items-center gap-2 border-t border-gray-700 pt-2 text-sm text-gray-200"
                x-on:click="copy(@js(__('Message copied.')), @js(__('Could not copy the message.')))"
                data-test="reaction-copy-{{ $message->id }}"
            >
                <flux:icon.clipboard-document class="size-4" />
                {{ __('Copy text') }}
            </button>
        </x-reaction-picker>
    </div>
@else
    {{ $slot }}
@endif
