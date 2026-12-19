<div class="space-y-4 bg-gray-900 px-4 py-5 shadow-sm sm:rounded-md sm:p-6">
    @error('request')
        <flux:callout
            variant="danger"
            icon="exclamation-triangle"
            :heading="$message"
        />
    @enderror

    @if ($this->access === 'not-linked')
        <p class="text-sm text-gray-300">
            {{ __('Link your Discord account to request a thread. Log in with Discord using the same email address as your Forge account and it is linked automatically.') }}
        </p>
    @elseif ($this->access === 'not-viewer')
        <p class="text-sm text-gray-300">
            {{ __('Your linked Discord account cannot see the thread channel. Join the Discord server and get access to the channel, then come back to request a thread.') }}
            @if (config('discord-panel.invite_url'))
                <a
                    href="{{ config('discord-panel.invite_url') }}"
                    class="text-cyan-400 hover:underline"
                    target="_blank"
                    rel="noopener noreferrer"
                >{{ __('Join the Discord server') }}</a>
            @endif
        </p>
    @else
        @if ($this->approved)
            <div
                wire:key="approved-{{ $this->approved->id }}"
                class="space-y-2"
            >
                @if ($this->approved->thread)
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <span class="font-medium text-gray-100">{{ $this->approved->thread->name }}</span>
                        <flux:badge
                            size="sm"
                            color="green"
                        >{{ __('Approved') }}</flux:badge>
                        <a
                            href="{{ $this->approved->thread->url() }}"
                            class="text-sm text-cyan-400 hover:underline"
                            target="_blank"
                            rel="noopener noreferrer"
                        >{{ __('Open in Discord') }}</a>
                    </div>
                @else
                    <flux:callout
                        variant="warning"
                        icon="exclamation-triangle"
                        :heading="__('This thread was deleted in Discord.')"
                    />
                @endif
                <flux:button
                    wire:click="withdraw({{ $this->approved->id }})"
                    wire:confirm="{{ __('Remove this thread from the mod page?') }}"
                    variant="danger"
                    size="sm"
                    data-test="discord-thread-remove"
                >{{ __('Remove') }}</flux:button>
            </div>
        @endif

        @if ($this->pending)
            <div
                wire:key="pending-{{ $this->pending->id }}"
                class="space-y-2"
            >
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                    @if ($this->pending->thread)
                        <span class="font-medium text-gray-100">{{ $this->pending->thread->name }}</span>
                    @else
                        <span class="text-gray-400">{{ __('Deleted in Discord') }}</span>
                    @endif
                    <flux:badge
                        size="sm"
                        color="amber"
                    >{{ __('Waiting for moderator review') }}</flux:badge>
                </div>
                <flux:button
                    wire:click="withdraw({{ $this->pending->id }})"
                    size="sm"
                    data-test="discord-thread-withdraw"
                >{{ __('Withdraw') }}</flux:button>
            </div>
        @endif

        @if ($this->ended)
            <div class="space-y-1 text-sm">
                <div class="font-medium text-gray-100">
                    {{ $this->ended->status === \App\Enums\ModDiscordThreadStatus::Denied ? __('Your last request was denied') : __('The approval was revoked') }}
                </div>
                @if ($this->ended->reason)
                    <p class="text-gray-300">{{ $this->ended->reason }}</p>
                @endif
            </div>
        @endif

        @unless ($this->pending)
            <flux:button
                wire:click="openModal"
                variant="primary"
                size="sm"
                class="bg-cyan-700 text-white hover:bg-cyan-600"
                data-test="discord-thread-open"
            >
                @if ($this->approved)
                    {{ __('Request a different thread') }}
                @elseif ($this->ended)
                    {{ __('Request again') }}
                @else
                    {{ __('Request a Discord thread') }}
                @endif
            </flux:button>
        @endunless

        <flux:modal
            wire:model.self="showModal"
            class="md:w-[500px]"
        >
            <div class="flex flex-col gap-4">
                <flux:heading size="lg">{{ __('Request a Discord thread') }}</flux:heading>

                <flux:select
                    wire:model.live="threadId"
                    variant="combobox"
                    :filter="false"
                    :label="__('Thread')"
                    :placeholder="__('Search for a thread...')"
                >
                    <x-slot name="input">
                        <flux:select.input wire:model.live="search" />
                    </x-slot>

                    @foreach ($this->threads as $thread)
                        <flux:select.option
                            :value="(string) $thread->id"
                            wire:key="thread-{{ $thread->id }}"
                        >
                            {{ $thread->name }}
                            @if ($thread->owner_discord_id !== null && in_array($thread->owner_discord_id, $this->ownDiscordIds, true))
                                <span class="ml-2 text-xs text-green-400">{{ __('Started by you') }}</span>
                            @endif
                        </flux:select.option>
                    @endforeach

                    <x-slot name="empty">
                        <flux:select.option.empty when-loading="{{ __('Searching...') }}">
                            {{ __('No threads found.') }}
                        </flux:select.option.empty>
                    </x-slot>
                </flux:select>

                @error('threadId')
                    <flux:text
                        class="text-red-400"
                        data-test="discord-thread-error"
                    >{{ $message }}</flux:text>
                @enderror

                <div class="flex justify-end gap-2">
                    <flux:button
                        variant="ghost"
                        wire:click="$set('showModal', false)"
                    >{{ __('Cancel') }}</flux:button>
                    <flux:button
                        wire:click="submit"
                        x-bind:disabled="!$wire.threadId"
                        variant="primary"
                        data-test="discord-thread-submit"
                    >{{ __('Send request') }}</flux:button>
                </div>
            </div>
        </flux:modal>
    @endif
</div>
