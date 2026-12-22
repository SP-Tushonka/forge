@php
    $options = $candidates();
    $only = $options->count() === 1 ? $options->first() : null;
@endphp

@if ($only !== null)
    <div
        class="space-y-3"
        x-effect="$wire.moderationWarnUserId = $wire.moderationWarn ? {{ $only['user']->id }} : null"
    >
        <flux:checkbox
            wire:model="moderationWarn"
            :label="__('Warn :name', ['name' => $only['user']->name])"
        />
        <div x-show="$wire.moderationWarn">
            <x-user.warning-outcome :outcome="$only['outcome']" />
        </div>
    </div>
@else
    <div class="space-y-3">
        <flux:checkbox
            wire:model="moderationWarn"
            :label="__('Warn a team member')"
        />
        <div
            x-show="$wire.moderationWarn"
            class="space-y-3"
        >
            <flux:select
                variant="listbox"
                wire:model="moderationWarnUserId"
                :label="__('Who to warn')"
                :placeholder="__('Pick a user...')"
            >
                @foreach ($options as $candidate)
                    <flux:select.option
                        wire:key="warn-option-{{ $candidate['user']->id }}"
                        :value="$candidate['user']->id"
                        :disabled="$candidate['outcome'] === null"
                    >
                        {{ $candidate['user']->name }}{{ $candidate['outcome'] === null ? __(" (can't be warned)") : '' }}
                    </flux:select.option>
                @endforeach
            </flux:select>

            @foreach ($options->whereNotNull('outcome') as $candidate)
                <div
                    wire:key="warn-outcome-{{ $candidate['user']->id }}"
                    x-show="$wire.moderationWarnUserId == {{ $candidate['user']->id }}"
                >
                    <x-user.warning-outcome :outcome="$candidate['outcome']" />
                </div>
            @endforeach
        </div>
    </div>
@endif
