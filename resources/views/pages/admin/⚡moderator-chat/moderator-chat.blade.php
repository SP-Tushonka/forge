<div>
    <x-slot name="header">
        <h2 class="text-xl font-semibold leading-tight text-gray-200">
            {{ __('Moderator Chats') }}
        </h2>
    </x-slot>

    <div class="max-w-page mx-auto px-6 lg:px-8">
        <div class="mt-6 flex flex-col gap-4 sm:mt-0 lg:flex-row lg:items-start">
            <div
                id="moderator-chats-list"
                class="w-full overflow-hidden rounded-lg border border-gray-700 bg-gray-900 shadow-sm lg:w-80"
            >
                <div class="border-b border-gray-700 p-4">
                    <flux:radio.group
                        wire:model.live="status"
                        variant="segmented"
                        size="sm"
                        :aria-label="__('Status')"
                    >
                        <flux:radio
                            value="open"
                            :label="__('Open')"
                        />
                        <flux:radio
                            value="closed"
                            :label="__('Closed')"
                        />
                    </flux:radio.group>
                </div>

                <div class="divide-y divide-gray-700">
                    @forelse ($this->chats as $chat)
                        @php($chatUser = $chat->moderatorChatUser())
                        <a
                            href="{{ route('moderator-chat', ['conversationHash' => $chat->hash_id, 'status' => $status]) }}"
                            wire:navigate
                            wire:key="moderator-chat-{{ $chat->id }}"
                            class="{{ $this->selected?->id === $chat->id ? 'bg-gray-950 border-l-4 border-blue-500' : 'hover:bg-gray-800' }} flex items-center gap-3 p-4"
                        >
                            <flux:avatar
                                src="{{ $chatUser?->profile_photo_url }}"
                                size="sm"
                                circle
                                color="auto"
                                color:seed="{{ $chatUser?->id }}"
                            />
                            <div class="min-w-0 flex-1">
                                <div class="flex items-center justify-between gap-2">
                                    <span
                                        class="truncate text-sm font-medium text-gray-100">{{ $chatUser?->name }}</span>
                                    @if ($chat->isWaitingOnStaff($this->moderatorId))
                                        <flux:badge
                                            color="amber"
                                            size="sm"
                                            data-test="waiting-{{ $chat->hash_id }}"
                                        >{{ __('Waiting') }}</flux:badge>
                                    @endif
                                </div>
                                @if ($chat->lastMessage)
                                    <div class="truncate text-xs text-gray-400">
                                        @if ($chat->lastMessage->user_id === $this->moderatorId)
                                            {{ __('Moderator') . ' (' . ($chat->lastMessage->author?->name ?? __('former staff')) . '):' }}
                                        @endif
                                        {{ Str::limit($chat->lastMessage->content, 50) }}
                                    </div>
                                @endif
                            </div>
                        </a>
                    @empty
                        <div class="p-8 text-center text-sm text-gray-400">
                            {{ __('No moderator chats.') }}
                        </div>
                    @endforelse
                </div>

                @if ($this->chats->hasPages())
                    <div class="border-t border-gray-700 px-4 py-3">
                        {{ $this->chats->links(data: ['scrollTo' => '#moderator-chats-list']) }}
                    </div>
                @endif
            </div>

            <div
                class="flex w-full flex-col overflow-hidden rounded-lg border border-gray-700 bg-gray-900 shadow-sm lg:flex-1"
                @if ($this->selected) wire:poll.15s="refreshChat" @endif
            >
                @if ($this->selected)
                    @php($chatUser = $this->selected->moderatorChatUser())
                    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-700 p-4">
                        <div class="flex items-center gap-3">
                            <flux:avatar
                                src="{{ $chatUser?->profile_photo_url }}"
                                size="sm"
                                circle
                                color="auto"
                                color:seed="{{ $chatUser?->id }}"
                            />
                            <a
                                href="{{ $chatUser?->profile_url }}"
                                class="group font-medium text-gray-100"
                            >
                                <x-user-name
                                    :user="$chatUser"
                                    class="group-hover:underline"
                                />
                            </a>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            @unless ($this->selected->isClosed())
                                <flux:button
                                    size="sm"
                                    variant="ghost"
                                    :icon="$this->isSubscribed ? 'bell-slash' : 'bell'"
                                    wire:click="toggleSubscription"
                                    data-test="subscribe-button"
                                >{{ $this->isSubscribed ? __('Unsubscribe') : __('Subscribe') }}</flux:button>
                                @if ($this->moderationEmailsOff)
                                    <flux:tooltip>
                                        <flux:icon.exclamation-triangle
                                            variant="mini"
                                            class="text-amber-400"
                                        />
                                        <flux:tooltip.content class="max-w-xs">
                                            {{ __("Your moderation emails are turned off in your notification settings, so subscribing won't email you.") }}
                                        </flux:tooltip.content>
                                    </flux:tooltip>
                                @endif
                            @endunless
                            @if ($this->selected->isWaitingOnStaff($this->moderatorId))
                                <flux:button
                                    size="sm"
                                    variant="ghost"
                                    icon="check"
                                    wire:click="markViewed({{ $this->selected->last_message_id }})"
                                >{{ __('Mark as viewed') }}</flux:button>
                            @endif
                            <flux:button
                                size="sm"
                                variant="ghost"
                                icon="shield-check"
                                href="{{ route('moderation-history', ['type' => 'user', 'id' => $chatUser?->id]) }}"
                                wire:navigate
                            >{{ __('Moderation History') }}</flux:button>
                        </div>
                    </div>

                    <div
                        class="max-h-[60vh] min-h-[300px] flex-1 space-y-4 overflow-y-auto p-4"
                        x-data
                        x-init="$el.scrollTop = $el.scrollHeight"
                        x-on:moderator-chat-sent.window="$nextTick(() => $el.scrollTop = $el.scrollHeight)"
                    >
                        @foreach ($this->thread as $message)
                            @if ($message->user_id === $this->moderator->id)
                                <div
                                    wire:key="message-{{ $message->id }}"
                                    class="flex flex-col items-end"
                                >
                                    <div class="mb-1 px-2 text-xs text-gray-400">
                                        {{ __('Moderator') }} ({{ $message->author?->name ?? __('former staff') }})
                                    </div>
                                    @if ($message->tracking_event_id)
                                        <div
                                            class="w-full max-w-[85%] rounded-lg border border-gray-600 bg-gray-800 px-4 py-3 text-gray-100 lg:max-w-[70%]">
                                            <div class="user-markdown-message max-w-none text-sm">
                                                {!! $message->content_html !!}</div>
                                        </div>
                                    @else
                                        <div
                                            class="max-w-[85%] rounded-lg bg-blue-500 px-3 py-1.5 text-white lg:max-w-[70%]">
                                            <div class="user-markdown-message max-w-none text-sm">
                                                {!! $message->content_html !!}</div>
                                        </div>
                                    @endif
                                    <div class="mt-1 px-2 text-xs text-gray-400">
                                        {{ $message->created_at?->dynamicFormat() }}
                                    </div>
                                </div>
                            @else
                                <div
                                    wire:key="message-{{ $message->id }}"
                                    class="flex items-start gap-2"
                                >
                                    <flux:avatar
                                        src="{{ $chatUser?->profile_photo_url }}"
                                        size="sm"
                                        circle
                                        color="auto"
                                        color:seed="{{ $chatUser?->id }}"
                                        class="flex-shrink-0"
                                    />
                                    <div class="flex max-w-[85%] flex-col items-start lg:max-w-[70%]">
                                        <div class="rounded-lg bg-gray-800 px-3 py-1.5 text-gray-100">
                                            <div class="user-markdown-message max-w-none text-sm">
                                                {!! $message->content_html !!}</div>
                                        </div>
                                        <div class="mt-1 px-2 text-xs text-gray-400">
                                            {{ $message->created_at?->dynamicFormat() }}
                                        </div>
                                    </div>
                                </div>
                            @endif
                        @endforeach
                    </div>

                    @if ($this->selected->isClosed())
                        <div class="border-t border-gray-700 p-4 text-center text-sm text-gray-400">
                            {{ __('This chat is closed.') }}
                        </div>
                    @else
                        <div
                            class="border-t border-gray-700 p-4"
                            data-join-warning="{{ $this->needsJoinWarning ? 'true' : 'false' }}"
                            x-data="{
                                joinConfirmed: false,
                                typing: false,
                                typingTimer: null,
                                typed() {
                                    if (!this.joinConfirmed && this.$root.dataset.joinWarning === 'true') {
                                        $flux.modal('moderator-chat-join-warning').show()
                                    }
                            
                                    if (!this.typing) {
                                        this.typing = true
                                        $wire.startTyping()
                                    }
                            
                                    clearTimeout(this.typingTimer)
                                    this.typingTimer = setTimeout(() => this.stopTyping(), 1500)
                                },
                                stopTyping() {
                                    clearTimeout(this.typingTimer)
                            
                                    if (this.typing) {
                                        this.typing = false
                                        $wire.stopTyping()
                                    }
                                },
                                continueJoin() {
                                    this.joinConfirmed = true
                                    $flux.modal('moderator-chat-join-warning').close()
                                },
                                cancelJoin() {
                                    $wire.messageText = ''
                                    this.stopTyping()
                                    $flux.modal('moderator-chat-join-warning').close()
                                    this.$refs.composer.blur()
                                },
                            }"
                        >
                            <form
                                wire:submit="send"
                                class="flex items-end gap-2"
                            >
                                <div class="min-w-0 flex-1">
                                    <flux:textarea
                                        wire:model="messageText"
                                        x-ref="composer"
                                        x-on:input="typed()"
                                        rows="2"
                                        maxlength="1000"
                                        :placeholder="__('Reply as Moderator...')"
                                    />
                                </div>
                                <flux:button
                                    type="submit"
                                    variant="primary"
                                    icon="paper-airplane"
                                    square
                                    :aria-label="__('Send')"
                                />
                            </form>
                            <flux:error name="messageText" />

                            @if ($this->needsJoinWarning)
                                <flux:modal
                                    name="moderator-chat-join-warning"
                                    class="md:w-[500px]"
                                >
                                    <div class="space-y-6">
                                        <flux:text class="text-gray-100">
                                            {{ __('Another moderator is already part of this chat, are you sure you want to continue typing?') }}
                                        </flux:text>
                                        <div class="flex justify-end gap-3">
                                            <flux:button
                                                variant="ghost"
                                                x-on:click="cancelJoin()"
                                            >{{ __('Cancel') }}</flux:button>
                                            <flux:button
                                                variant="primary"
                                                x-on:click="continueJoin()"
                                            >{{ __('Continue') }}</flux:button>
                                        </div>
                                    </div>
                                </flux:modal>
                            @endif
                        </div>
                    @endif
                @else
                    <div class="flex min-h-[300px] flex-col items-center justify-center p-8 text-center">
                        <flux:icon.shield-check class="mb-4 h-12 w-12 text-gray-600" />
                        <p class="text-gray-400">{{ __('Select a chat') }}</p>
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>
