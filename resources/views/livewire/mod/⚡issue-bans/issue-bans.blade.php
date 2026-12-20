<div>
    @forelse ($this->bans as $ban)
        <div
            wire:key="issue-ban-{{ $ban->id }}"
            class="flex items-start justify-between gap-4 border-b border-gray-800 py-3 last:border-0"
        >
            <div class="min-w-0">
                <p class="font-medium text-gray-100">{{ $ban->user->name }}</p>
                <p class="text-xs text-gray-400">
                    {{ $ban->expires_at ? __('Until :date', ['date' => $ban->expires_at->setTimezone($this->timezone)->toFormattedDayDateString()]) : __('Permanent') }}
                    @if ($ban->bannedBy)
                        , {{ __('by :name', ['name' => $ban->bannedBy->name]) }}
                    @endif
                </p>
                @if ($ban->reason)
                    <p class="mt-1 text-sm text-gray-300">{{ $ban->reason }}</p>
                @endif
            </div>
            <div>
                <flux:modal.trigger name="lift-issue-ban-{{ $ban->id }}">
                    <flux:button
                        size="sm"
                        x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false"
                    >{{ __('Unban') }}</flux:button>
                </flux:modal.trigger>

                <flux:modal
                    name="lift-issue-ban-{{ $ban->id }}"
                    class="md:w-96"
                >
                    <div class="space-y-4">
                        <flux:heading size="lg">{{ __('Lift this ban?') }}</flux:heading>

                        @if ($this->requiresReason)
                            <flux:textarea
                                wire:model="liftReason"
                                label="{{ __('Reason') }}"
                                badge="Required"
                                rows="3"
                            />

                            <x-moderation.report-picker :target="$this->mod" />
                        @endif

                        <div class="flex justify-end gap-2">
                            <flux:modal.close>
                                <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                            </flux:modal.close>
                            <flux:button
                                variant="primary"
                                wire:click="unban({{ $ban->id }})"
                                x-bind:disabled="$wire.moderationReportId && $wire.moderationResolveReport && !$wire.liftReason.trim()"
                                data-test="issue-unban-{{ $ban->id }}"
                            >{{ __('Unban') }}</flux:button>
                        </div>
                    </div>
                </flux:modal>
            </div>
        </div>
    @empty
        <p class="py-4 text-sm text-gray-400">{{ __('Nobody is banned from this mod\'s issues.') }}</p>
    @endforelse
</div>
