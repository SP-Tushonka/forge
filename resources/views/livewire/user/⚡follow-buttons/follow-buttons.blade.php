@props(['isFollowing'])

<form>
    @if ($this->isBlockedFromFollowing)
        {{-- No buttons are shown when a block relationship exists --}}
    @elseif ($isFollowing)
        {{-- Following button --}}
        <flux:button
            wire:click="unfollow"
            variant="outline"
            size="{{ $size }}"
            class="whitespace-nowrap"
            aria-label="{{ __('Following') }}"
        >
            <div class="flex items-center">
                <flux:icon.heart
                    variant="solid"
                    class="{{ $size === 'xs' ? 'size-3' : 'size-4' }} text-red-500 sm:mr-1.5"
                />
                <span class="max-sm:hidden">{{ __('Following') }}</span>
            </div>
        </flux:button>
    @else
        {{-- Follow button --}}
        <flux:button
            wire:click="follow"
            variant="outline"
            size="{{ $size }}"
            class="whitespace-nowrap"
            aria-label="{{ __('Follow') }}"
        >
            <div class="flex items-center">
                <flux:icon.heart
                    variant="outline"
                    class="{{ $size === 'xs' ? 'size-3' : 'size-4' }} text-white sm:mr-1.5"
                />
                <span class="max-sm:hidden">{{ __('Follow') }}</span>
            </div>
        </flux:button>
    @endif
</form>
