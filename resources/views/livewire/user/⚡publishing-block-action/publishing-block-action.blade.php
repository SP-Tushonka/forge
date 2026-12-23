@php
    $blocked = $this->currentBlock !== null;
    $icon = $blocked ? 'lock-open' : 'lock-closed';
    $title = $blocked
        ? __('Unblock from :subjects', ['subjects' => $this->kind->label()])
        : __('Block from :subjects', ['subjects' => $this->kind->label()]);
@endphp

<div>
    <flux:menu.item
        wire:click="openModal"
        :icon="$icon"
    >
        {{ $title }}
    </flux:menu.item>

    @teleport('body')
        <flux:modal
            name="publishing-block-{{ $this->kind->value }}-modal"
            wire:model.self="showModal"
            class="md:w-[500px] lg:w-[600px]"
        >
            {{-- The body counts the member's items, so it is only built while open. --}}
            @if ($showModal)
                <div class="mb-6 flex items-center gap-3 border-b border-gray-700 pb-6">
                    <flux:icon
                        :name="$icon"
                        class="h-8 w-8 text-amber-500"
                    />
                    <flux:heading
                        size="xl"
                        class="text-gray-100"
                    >
                        {{ $title }}: {{ $this->user->name }}
                    </flux:heading>
                </div>

                <div class="space-y-6">
                    @unless ($blocked)
                        @php
                            ['own' => $own, 'others' => $others] = $this->affected;
                        @endphp

                        <flux:callout
                            variant="warning"
                            icon="exclamation-triangle"
                        >
                            <flux:callout.text>
                                @if ($own > 0)
                                    <p>{{ __('This unpublishes :count :subjects right away.', ['count' => $own, 'subjects' => $this->kind->noun($own)]) }}
                                    </p>
                                @endif
                                @if ($others > 0)
                                    <p>{{ trans_choice(
                                        '{1} The page of :count addon by another member on :mods will be unavailable too.|[2,*] The pages of :count addons by other members on :mods will be unavailable too.',
                                        $others,
                                        ['mods' => $own === 1 ? __('that mod') : __('those mods')],
                                    ) }}
                                    </p>
                                @endif
                                <p>{{ __('Until the block is lifted, they can only delete their :subjects.', ['subjects' => $this->kind->noun()]) }}
                                </p>
                            </flux:callout.text>
                        </flux:callout>
                    @endunless

                    <flux:textarea
                        wire:model="reason"
                        label="{{ __('Reason') }}"
                        badge="Required"
                        description="{{ __('Internal. Moderators and Staff only.') }}"
                        rows="3"
                    />

                    <x-moderation.user-message-field model="userMessage" />

                    <x-moderation.report-picker :target="$this->user" />

                    @if ($blocked && $this->restorableCount > 0)
                        @php
                            $restorable = $this->restorableCount;
                            $label = __('Republish the :count :subjects this block unpublished', [
                                'count' => $restorable,
                                'subjects' => $this->kind->noun($restorable),
                            ]);
                            $description = trans_choice(
                                '{1} It returns with its original publish date.|[2,*] They return with their original publish dates.',
                                $restorable,
                            );
                        @endphp

                        <flux:checkbox
                            wire:model="republish"
                            :label="$label"
                            :description="$description"
                        />
                    @endif
                </div>

                <div class="mt-6 flex items-center justify-end gap-3 border-t border-gray-700 pt-6">
                    <flux:button
                        x-on:click="$wire.showModal = false"
                        variant="outline"
                        size="sm"
                    >
                        {{ __('Cancel') }}
                    </flux:button>
                    <flux:button
                        wire:click="{{ $blocked ? 'submitUnblock' : 'submitBlock' }}"
                        x-bind:disabled="!$wire.reason.trim() || !$wire.userMessage.trim()"
                        variant="{{ $blocked ? 'primary' : 'danger' }}"
                        size="sm"
                        :icon="$icon"
                    >
                        @if ($blocked)
                            {{ __('Unblock') }}
                        @elseif ($this->affected['own'] > 0)
                            {{ __('Block and unpublish :count :subjects', ['count' => $this->affected['own'], 'subjects' => $this->kind->noun($this->affected['own'])]) }}
                        @else
                            {{ $title }}
                        @endif
                    </flux:button>
                </div>
            @endif
        </flux:modal>
    @endteleport
</div>
