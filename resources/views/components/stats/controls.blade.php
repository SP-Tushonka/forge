@props(['range', 'options' => null, 'grains' => [App\Enums\StatsGrain::Daily, App\Enums\StatsGrain::Weekly], 'allowedGrains' => null])

@php
    $options ??= Arr::mapWithKeys(
        App\Support\DataTransferObjects\StatsRange::ALLOWED_DAYS,
        fn(int $days): array => [$days => $days . 'd'],
    );
    $allowedGrains ??= $range->days === 7 ? [App\Enums\StatsGrain::Daily] : $grains;
@endphp

<div {{ $attributes->class('flex flex-wrap items-center gap-3') }}>
    <flux:radio.group
        wire:model.live="days"
        variant="segmented"
        size="sm"
        :aria-label="__('Range')"
    >
        @foreach ($options as $value => $label)
            <flux:radio
                value="{{ $value }}"
                :label="$label"
            />
        @endforeach
    </flux:radio.group>

    <flux:radio.group
        wire:model.live="grain"
        variant="segmented"
        size="sm"
        :aria-label="__('Grouping')"
    >
        @foreach ($grains as $grain)
            <flux:radio
                value="{{ $grain->value }}"
                :label="__(ucfirst($grain->value))"
                :disabled="!in_array($grain, $allowedGrains, true)"
            />
        @endforeach
    </flux:radio.group>
</div>
