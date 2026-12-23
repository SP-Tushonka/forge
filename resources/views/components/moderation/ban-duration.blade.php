@props(['label' => __('Ban Duration'), 'canKeep' => false])

<div>
    <flux:radio.group
        wire:model="banDuration"
        :label="$label"
        class="text-left"
    >
        @if ($canKeep)
            <flux:radio
                value="{{ App\Actions\Staff\ChangeBan::KEEP }}"
                :label="__('Keep the current end')"
            />
        @endif
        @foreach (App\Actions\Staff\BanUser::DURATIONS as $value => $name)
            <flux:radio
                wire:key="ban-duration-{{ $value }}"
                :value="$value"
                :label="__($name)"
            />
        @endforeach
        <flux:radio
            value="custom"
            :label="__('Custom')"
        />
    </flux:radio.group>

    <div
        x-show="$wire.banDuration === 'custom'"
        class="space-y-2 pt-3 text-left"
    >
        <div class="flex gap-2">
            <div class="w-28">
                <flux:input
                    type="number"
                    min="1"
                    step="1"
                    wire:model="customBanAmount"
                    :aria-label="__('Custom ban length')"
                />
            </div>
            <div class="w-32">
                <flux:select
                    wire:model="customBanUnit"
                    :aria-label="__('Hours or days')"
                >
                    <flux:select.option value="hours">{{ __('Hours') }}</flux:select.option>
                    <flux:select.option value="days">{{ __('Days') }}</flux:select.option>
                </flux:select>
            </div>
        </div>
        <flux:text size="sm">{{ __('Between 1 hour and 60 days.') }}</flux:text>
        <flux:error name="customBanAmount" />
    </div>
</div>
