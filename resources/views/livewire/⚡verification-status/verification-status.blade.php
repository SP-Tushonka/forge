<div class="inline-flex flex-wrap items-center gap-x-2 gap-y-1">
    @if ($this->displayStatus || ($this->canManage && $this->isEligible))
        <flux:modal.trigger name="{{ $modalName }}">
            <button
                type="button"
                data-test="verification-status-shield"
                class="cursor-pointer"
            >
                <flux:tooltip
                    content="{{ $this->tooltip }}"
                    position="right"
                >
                    <flux:icon
                        :icon="$this->shieldIcon"
                        :variant="$this->shieldVariant"
                        class="{{ $this->shieldClasses }} size-6"
                    />
                </flux:tooltip>
            </button>
        </flux:modal.trigger>
    @endif
    @if ($this->holdState !== null)
        <span class="min-w-0 max-w-52 grow basis-40 text-xs font-normal text-gray-400">
            @if ($this->holdState === 'checking')
                {{ __('Being checked. Goes public when it passes.') }}
            @elseif ($this->holdState === 'failed')
                {{ __('Hidden: failed the file check.') }}
                <flux:modal.trigger name="{{ $modalName }}">
                    <button
                        type="button"
                        class="cursor-pointer text-gray-200 underline hover:text-white"
                    >{{ __('See why') }}</button>
                </flux:modal.trigger>
            @else
                {{ __("Hidden: the check couldn't finish. Trying again within the hour.") }}
            @endif
        </span>
    @endif
</div>
