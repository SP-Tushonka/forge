<div
    wire:poll.60s
    x-data
    x-on:moderator-chat-waiting-changed.window="$wire.$refresh()"
>
    <div
        x-data="{ moderatorChatDropdownOpen: false }"
        x-on:keydown.esc.window="moderatorChatDropdownOpen = false"
        class="relative"
    >
        <flux:button
            variant="subtle"
            square="true"
            class="group relative"
            x-on:click="moderatorChatDropdownOpen = !moderatorChatDropdownOpen"
            x-bind:aria-expanded="moderatorChatDropdownOpen"
            aria-haspopup="true"
            aria-label="{{ __('Moderator chats') }}"
        >
            <flux:icon.shield-check
                variant="mini"
                class="text-white"
            />
            @if ($this->waitingCount > 0)
                <span
                    class="absolute -right-1 -top-1 flex h-4 w-4 items-center justify-center rounded-full bg-red-600 text-[10px] font-bold text-white"
                    data-test="moderator-chat-waiting-count"
                >
                    {{ $this->waitingCount > 9 ? '9+' : $this->waitingCount }}
                </span>
            @endif
        </flux:button>

        <div
            x-cloak
            x-show="moderatorChatDropdownOpen"
            x-transition
            x-on:click.outside="moderatorChatDropdownOpen = false"
            class="absolute right-0 top-11 z-[100] flex w-full min-w-[20rem] flex-col overflow-hidden rounded-xl border border-gray-700 bg-gray-800"
            role="menu"
        >
            <div class="border-b border-gray-700 px-4 py-3">
                <h3 class="text-sm font-semibold text-white">{{ __('Moderator chats') }}</h3>
            </div>

            <div class="flex flex-col divide-y divide-gray-700">
                <div class="flex flex-col py-2">
                    @forelse ($this->recentChats as $chat)
                        @php($chatUser = $chat->moderatorChatUser())
                        <a
                            href="{{ route('moderator-chat', ['conversationHash' => $chat->hash_id]) }}"
                            wire:navigate
                            wire:key="nav-moderator-chat-{{ $chat->id }}"
                            x-on:click="moderatorChatDropdownOpen = false"
                            class="focus-visible:outline-hidden block px-4 py-2 text-sm text-slate-300 hover:bg-slate-100/5 hover:text-white focus-visible:bg-slate-100/10 focus-visible:text-white"
                            role="menuitem"
                        >
                            <div class="flex items-center gap-3">
                                <flux:avatar
                                    src="{{ $chatUser?->profile_photo_url }}"
                                    size="sm"
                                    circle
                                    color="auto"
                                    color:seed="{{ $chatUser?->id }}"
                                    class="flex-shrink-0"
                                />
                                <div class="min-w-0 flex-1">
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="truncate text-sm font-medium">{{ $chatUser?->name }}</span>
                                        @if ($chat->isWaitingOnStaff($this->moderatorId))
                                            <flux:badge
                                                color="amber"
                                                size="sm"
                                                class="px-1.5 py-0 text-[10px]"
                                            >{{ __('Waiting') }}</flux:badge>
                                        @endif
                                    </div>
                                    @if ($chat->lastMessage)
                                        <div class="mt-0.5 truncate text-xs text-slate-400">
                                            @if ($chat->lastMessage->user_id === $this->moderatorId)
                                                {{ __('Moderator') }} ·
                                                {{ $chat->lastMessage->author?->name ?? __('former staff') }}:
                                            @endif
                                            {{ Str::limit($chat->lastMessage->content, 40) }}
                                        </div>
                                    @endif
                                </div>
                            </div>
                        </a>
                    @empty
                        <div class="px-4 py-6 text-center text-sm text-slate-400">
                            {{ __('No moderator chats.') }}
                        </div>
                    @endforelse
                </div>
                <div class="flex flex-col py-1.5">
                    <a
                        href="{{ route('moderator-chat') }}"
                        wire:navigate
                        x-on:click="moderatorChatDropdownOpen = false"
                        class="focus-visible:outline-hidden flex items-center gap-2 bg-gray-800 px-4 py-2 text-sm text-slate-300 hover:bg-slate-100/5 hover:text-white focus-visible:bg-slate-100/10 focus-visible:text-white"
                        role="menuitem"
                    >
                        <flux:icon.arrow-right class="h-4 w-4" />
                        {{ __('View all') }}
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>
