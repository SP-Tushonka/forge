<div>
    <flux:modal
        name="change-ban"
        wire:model.self="showModal"
        class="md:w-[500px] lg:w-[600px]"
    >
        @if ($showModal && $this->target)
            <form
                wire:submit="save"
                class="space-y-6 text-left"
            >
                <div>
                    <flux:heading size="lg">{{ __('Change Ban: :name', ['name' => $this->target->name]) }}
                    </flux:heading>
                    <flux:text class="mt-2">
                        @if ($this->currentBan?->expired_at)
                            {{ __('Currently ends :date.', ['date' => $this->currentBan->expired_at->format('F j, Y \a\t g:i A T')]) }}
                        @elseif ($this->currentBan)
                            {{ __('This ban is currently permanent.') }}
                        @endif
                    </flux:text>
                </div>

                <x-moderation.ban-duration
                    :label="__('New length, counted from today')"
                    can-keep
                />

                <flux:textarea
                    wire:model="banReason"
                    :label="__('Reason')"
                    :badge="__('Required')"
                    :description="__('The banned user sees this.')"
                    rows="3"
                />

                <flux:textarea
                    wire:model="changeReason"
                    :label="__('Why are you changing it?')"
                    :badge="__('Required')"
                    :description="__('Internal. Moderators and Staff only.')"
                    rows="3"
                />

                <x-moderation.report-picker :target="$this->target" />

                <div class="flex justify-end gap-3 border-t border-gray-700 pt-6">
                    <flux:button
                        x-on:click="$wire.showModal = false"
                        variant="outline"
                        size="sm"
                    >
                        {{ __('Cancel') }}
                    </flux:button>
                    <flux:button
                        type="submit"
                        variant="primary"
                        size="sm"
                        icon="pencil-square"
                    >
                        {{ __('Change Ban') }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
