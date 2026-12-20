<div>
    <flux:menu.item
        wire:click="openWarnModal"
        icon="exclamation-triangle"
    >
        {{ __('Warn User') }}
    </flux:menu.item>

    @teleport('body')
        <flux:modal
            name="warn-modal"
            wire:model.self="showWarnModal"
            class="md:w-[500px] lg:w-[600px]"
        >
            <div class="space-y-0">
                <div class="mb-6 border-b border-gray-700 pb-6">
                    <div class="flex items-center gap-3">
                        <flux:icon
                            name="exclamation-triangle"
                            class="h-8 w-8 text-amber-500"
                        />
                        <div>
                            <flux:heading
                                size="xl"
                                class="text-gray-100"
                            >
                                {{ __('Warn User') }}
                            </flux:heading>
                            <flux:text class="mt-1 text-sm text-gray-400">
                                {{ __('Issue a formal warning to this user') }}
                            </flux:text>
                        </div>
                    </div>
                </div>

                @php
                    $outcome = $this->outcome;
                @endphp

                <div class="space-y-6">
                    <x-user.warning-outcome :outcome="$outcome" />

                    <flux:textarea
                        wire:model="reason"
                        label="{{ __('Reason') }}"
                        badge="Required"
                        description="{{ __('Internal. Moderators and Staff only.') }}"
                        rows="3"
                    />

                    <x-moderation.user-message-field model="userMessage" />

                    <x-moderation.report-picker :target="$this->user" />
                </div>

                <div class="mt-6 flex items-center justify-end gap-3 border-t border-gray-700 pt-6">
                    <flux:button
                        x-on:click="$wire.showWarnModal = false"
                        variant="outline"
                        size="sm"
                    >
                        {{ __('Cancel') }}
                    </flux:button>
                    <flux:button
                        wire:click="warn"
                        x-bind:disabled="!$wire.reason.trim() || !$wire.userMessage.trim() || ($wire.moderationReportId && $wire
                            .moderationResolveReport && !$wire.reason.trim())"
                        variant="{{ $outcome->addsBan() ? 'danger' : 'primary' }}"
                        size="sm"
                        icon="exclamation-triangle"
                    >
                        {{ __('Warn User') }}
                    </flux:button>
                </div>
            </div>
        </flux:modal>
    @endteleport
</div>
