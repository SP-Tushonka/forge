@php
    $showCommentBans = $this->canManageCommentBans;
    $showIssueBans = $this->canManageIssueBans;
@endphp

<div>
    @if ($showCommentBans || $showIssueBans)
        <section
            id="bans"
            data-test="bans-section"
            class="mt-10 space-y-6"
        >
            <flux:heading size="lg">{{ __('Bans') }}</flux:heading>

            @if ($showCommentBans)
                @php
                    $timezone = $this->timezone;
                    $requiresReason = $this->requiresReason;
                @endphp
                <div
                    data-test="comment-bans"
                    class="rounded-lg bg-gray-900 shadow-xl"
                >
                    <div class="p-4 sm:px-6">
                        <flux:heading>{{ __('Banned from commenting') }}</flux:heading>
                        <flux:text
                            size="sm"
                            class="mt-1"
                        >
                            {{ __('Members barred from posting, replying to or editing comments here. To ban someone, use the menu on one of their comments.') }}
                        </flux:text>
                    </div>

                    <div class="border-t border-gray-800 px-4 sm:px-6">
                        @forelse ($this->commentBans as $ban)
                            @php
                                $bannedOn = $ban->updated_at->setTimezone($timezone)->toFormattedDayDateString();
                            @endphp
                            <div
                                wire:key="comment-ban-{{ $ban->id }}"
                                data-test="comment-ban-{{ $ban->id }}"
                                class="flex items-start justify-between gap-4 border-b border-gray-800 py-3 last:border-0"
                            >
                                <div class="min-w-0">
                                    <p class="break-words font-medium text-gray-100">{{ $ban->user->name }}</p>
                                    <p class="text-xs text-gray-400">
                                        {{ $ban->expires_at
                                            ? __('Until :date', ['date' => $ban->expires_at->setTimezone($timezone)->toFormattedDayDateString()])
                                            : __('Permanent') }}.
                                        {{ $ban->bannedBy
                                            ? __('Banned by :name on :date', ['name' => $ban->bannedBy->name, 'date' => $bannedOn])
                                            : __('Banned on :date', ['date' => $bannedOn]) }}
                                    </p>
                                    @if ($ban->reason)
                                        <p class="mt-1 break-words text-sm text-gray-300">{{ $ban->reason }}</p>
                                    @endif
                                </div>

                                <div>
                                    <flux:modal.trigger name="lift-comment-ban-{{ $ban->id }}">
                                        <flux:button
                                            size="sm"
                                            x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false"
                                            data-test="comment-unban-open-{{ $ban->id }}"
                                        >{{ __('Unban') }}</flux:button>
                                    </flux:modal.trigger>

                                    <flux:modal
                                        name="lift-comment-ban-{{ $ban->id }}"
                                        class="md:w-96"
                                    >
                                        <div class="space-y-4">
                                            <flux:heading size="lg">{{ __('Lift this ban?') }}</flux:heading>
                                            <flux:text class="break-words">
                                                {{ __(':name can comment here again straight away.', ['name' => $ban->user->name]) }}
                                            </flux:text>

                                            @if ($requiresReason)
                                                <flux:textarea
                                                    wire:model="liftReason"
                                                    :label="__('Reason')"
                                                    :badge="__('Required')"
                                                    :description="__('Recorded in the moderation log.')"
                                                    rows="3"
                                                />

                                                <x-moderation.report-picker :target="$this->subject" />
                                            @endif

                                            <div class="flex justify-end gap-2">
                                                <flux:modal.close>
                                                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                                                </flux:modal.close>
                                                <flux:button
                                                    variant="primary"
                                                    wire:click="liftCommentBan({{ $ban->id }})"
                                                    x-bind:disabled="$wire.moderationReportId && $wire.moderationResolveReport && !$wire
                                                        .liftReason.trim()"
                                                    data-test="comment-unban-{{ $ban->id }}"
                                                >{{ __('Unban') }}</flux:button>
                                            </div>
                                        </div>
                                    </flux:modal>
                                </div>
                            </div>
                        @empty
                            <p class="py-4 text-sm text-gray-400">{{ __('Nobody is banned from commenting here.') }}
                            </p>
                        @endforelse
                    </div>
                </div>
            @endif

            @if ($showIssueBans)
                <div
                    data-test="issue-bans"
                    class="rounded-lg bg-gray-900 shadow-xl"
                >
                    <div class="p-4 sm:px-6">
                        <flux:heading>{{ __('Banned from issues') }}</flux:heading>
                        <flux:text
                            size="sm"
                            class="mt-1"
                        >
                            {{ __('Members barred from opening or commenting on this mod\'s issues.') }}
                        </flux:text>
                    </div>

                    <div class="border-t border-gray-800 px-4 sm:px-6">
                        <livewire:mod.issue-bans
                            wire:key="mod-issue-bans-{{ $this->subjectId }}"
                            :mod-id="$this->subjectId"
                        />
                    </div>
                </div>
            @endif
        </section>
    @endif
</div>
