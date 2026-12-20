<div>
    <flux:modal
        name="comment-ban"
        wire:model.self="showBanModal"
        class="md:w-[480px]"
    >
        @if ($this->target)
            <form
                wire:submit="ban"
                class="space-y-5"
            >
                <div>
                    <flux:heading size="lg">{{ __('Ban :name from commenting', ['name' => $this->target->name]) }}
                    </flux:heading>
                    <flux:text class="mt-2">
                        {{ __("They won't be able to post, reply to or edit comments on :subject. Their existing comments stay up.", ['subject' => $this->subject->name]) }}
                    </flux:text>
                </div>

                <flux:radio.group
                    wire:model="duration"
                    :label="__('Duration')"
                >
                    <flux:radio
                        value="7"
                        :label="__('7 days')"
                    />
                    <flux:radio
                        value="30"
                        :label="__('30 days')"
                    />
                    <flux:radio
                        value="permanent"
                        :label="__('Permanent')"
                    />
                </flux:radio.group>

                <flux:textarea
                    wire:model="reason"
                    :label="__('Private note')"
                    :badge="$this->requiresReason ? __('Required') : null"
                    :description="__('Only staff and team members who can ban from commenting can see this.')"
                    rows="3"
                />

                @if ($this->requiresReason)
                    <x-moderation.report-picker :target="$this->target" />
                @endif

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button
                        type="submit"
                        variant="danger"
                        x-bind:disabled="$wire.moderationReportId && $wire.moderationResolveReport && !$wire.reason.trim()"
                        data-test="comment-ban-confirm"
                    >{{ __('Ban') }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
