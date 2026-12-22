@placeholder
    <div></div>
@endplaceholder

{{-- Livewire puts wire:id on the first tag after a line break, so an @if marker at the root sends it to the wrong element. A hidden root adds no gap to the column's flex layout. --}}
<div @class([
    'hidden' => $access === \App\Enums\DiscordPanelAccess::Hidden,
])>
    @if ($access === \App\Enums\DiscordPanelAccess::Unavailable)
        <div
            class="flex items-center gap-3 rounded-xl bg-gray-950 p-4 text-sm text-gray-400 shadow-md shadow-gray-950 drop-shadow-2xl sm:p-6"
            data-test="discord-panel-unavailable"
        >
            <x-discord.icon class="size-5" />
            {{ __('Discord discussion unavailable') }}
        </div>
    @elseif ($access !== \App\Enums\DiscordPanelAccess::Hidden)
        <div
            class="rounded-xl bg-gray-950 p-4 shadow-md shadow-gray-950 drop-shadow-2xl sm:p-6"
            data-test="discord-panel"
        >
            <h2 class="flex items-center gap-2 text-2xl font-bold text-gray-100">
                <x-discord.icon class="size-7" />
                {{ __('Discord Discussion') }}
            </h2>

            @if ($access === \App\Enums\DiscordPanelAccess::Viewer)
                <div
                    wire:key="discord-thread-{{ $thread->id }}"
                    x-data="discordThreadPanel({ threadId: '{{ $thread->id }}' })"
                >
                    <div class="mt-1 flex flex-wrap items-center gap-x-1.5 gap-y-1 text-sm text-gray-400">
                        <span class="font-semibold text-gray-100">{{ $thread->name }}</span>
                        @if (config('discord-panel.channel_name'))
                            <span>{{ __('in') }} #{{ config('discord-panel.channel_name') }}</span>
                        @endif
                        @if ($thread->archived)
                            <flux:badge
                                size="sm"
                                color="amber"
                            >{{ __('Archived') }}</flux:badge>
                        @endif
                        @if ($thread->locked)
                            <flux:badge
                                size="sm"
                                color="amber"
                            >{{ __('Locked') }}</flux:badge>
                        @endif
                    </div>

                    <div
                        wire:key="discord-list-{{ $thread->id }}-{{ $listKey }}"
                        wire:ignore
                        x-init="attach($el)"
                        data-at-start="{{ $atStart ? 'true' : 'false' }}"
                        class="mt-3 max-h-[32rem] overflow-y-auto overscroll-y-contain pr-1 [overflow-anchor:none]"
                    >
                        <div
                            data-history-loading
                            @if (!$historyLoading) hidden @endif
                            class="flex items-center justify-center gap-2 py-2 text-sm text-gray-500"
                        >
                            <flux:icon.loading class="size-4" />
                            {{ $empty ? __('Loading messages...') : __('Message history loading...') }}
                        </div>
                        <div data-sentinel></div>
                        {!! $messagesHtml !!}
                    </div>

                    <div class="mt-4 border-t border-gray-800 pt-4">
                        <flux:button
                            href="{{ $thread->url() }}"
                            target="_blank"
                            rel="noopener"
                            variant="primary"
                            class="w-full bg-cyan-700 text-white hover:bg-cyan-600"
                            data-test="discord-panel-reply"
                        >
                            <x-discord.icon class="size-5" />
                            {{ __('Reply in Discord') }}
                        </flux:button>
                    </div>
                </div>
            @else
                <p class="mt-3 text-sm text-gray-300">
                    {{ __('This mod has a discussion thread on the SPT Discord.') }}
                    @if ($access === \App\Enums\DiscordPanelAccess::Guest)
                        {{ __('Log in with Discord to read it here.') }}
                    @elseif ($access === \App\Enums\DiscordPanelAccess::NotLinked)
                        {{ __('To read it here, link your Discord account.') }}
                    @elseif (config('discord-panel.access_role_name'))
                        {{ __('Your linked Discord account cannot see it yet. Join the server and get the :role role to read it here.', ['role' => config('discord-panel.access_role_name')]) }}
                    @else
                        {{ __('Your linked Discord account cannot see it yet. Join the server and get access to the thread channel to read it here.') }}
                    @endif
                </p>

                @php($joinUrl = $access === \App\Enums\DiscordPanelAccess::NotLinked ? null : config('discord-panel.invite_url'))
                @if (
                    $access === \App\Enums\DiscordPanelAccess::Guest ||
                        $access === \App\Enums\DiscordPanelAccess::NotLinked ||
                        $joinUrl)
                    <div class="mt-4 flex flex-wrap gap-2 border-t border-gray-800 pt-4">
                        @if ($access === \App\Enums\DiscordPanelAccess::Guest)
                            <flux:button
                                href="{{ route('login.socialite', ['provider' => 'discord']) }}"
                                variant="primary"
                                class="flex-1 bg-cyan-700 text-white hover:bg-cyan-600"
                                data-test="discord-panel-login"
                            >
                                <x-discord.icon class="size-5" />
                                {{ __('Log in with Discord') }}
                            </flux:button>
                        @endif
                        @if ($access === \App\Enums\DiscordPanelAccess::NotLinked)
                            <flux:button
                                href="{{ auth()->user()->password === null ? route('profile.show') . '#connected-accounts' : route('discord.link', ['return' => $this->mod->detail_url]) }}"
                                variant="primary"
                                class="flex-1 bg-cyan-700 text-white hover:bg-cyan-600"
                                data-test="discord-panel-link"
                            >
                                <x-discord.icon class="size-5" />
                                {{ __('Link Discord account') }}
                            </flux:button>
                        @endif
                        @if ($joinUrl)
                            <flux:button
                                href="{{ $joinUrl }}"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="flex-1"
                                data-test="discord-panel-join"
                            >{{ __('Join the server') }}</flux:button>
                        @endif
                    </div>
                @endif
            @endif
        </div>
    @endif
</div>
