@props(['heading', 'series', 'colors' => null, 'note' => null])

@php
    $older = ['text' => 'text-stats-older', 'bg' => 'bg-stats-older'];
    $colors ??= [
        'v1' => ['text' => 'text-stats-version-1', 'bg' => 'bg-stats-version-1'],
        'v2' => ['text' => 'text-stats-version-2', 'bg' => 'bg-stats-version-2'],
        'v3' => ['text' => 'text-stats-version-3', 'bg' => 'bg-stats-version-3'],
        'v4' => ['text' => 'text-stats-version-4', 'bg' => 'bg-stats-version-4'],
        'v5' => ['text' => 'text-stats-version-5', 'bg' => 'bg-stats-version-5'],
    ];
@endphp

<section {{ $attributes->class('rounded-lg bg-gray-900 p-4 shadow-xl') }}>
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
        <flux:heading>{{ $heading }}</flux:heading>
        <div class="flex flex-wrap gap-4">
            @foreach ($series['labels'] as $field => $label)
                <flux:chart.legend :label="__($label)">
                    <flux:chart.legend.indicator :class="($colors[$field] ?? $older)['bg']" />
                </flux:chart.legend>
            @endforeach
        </div>
    </div>

    @if ($series['labels'] === [])
        <flux:text>{{ __('No downloads in this period.') }}</flux:text>
    @else
        <flux:chart
            :value="$series['rows']"
            class="aspect-[2/1] sm:aspect-[3/1]"
        >
            <flux:chart.svg>
                <flux:chart.stack>
                    @foreach (array_keys($series['labels']) as $field)
                        <flux:chart.bar
                            :field="$field"
                            :class="($colors[$field] ?? $older)['text']"
                            radius="4"
                        />
                    @endforeach
                </flux:chart.stack>
                <flux:chart.axis
                    axis="x"
                    field="date"
                    :format="['month' => 'short', 'day' => 'numeric']"
                >
                    <flux:chart.axis.tick />
                </flux:chart.axis>
                <flux:chart.axis axis="y">
                    <flux:chart.axis.grid />
                    <flux:chart.axis.tick />
                </flux:chart.axis>
            </flux:chart.svg>
            <flux:chart.tooltip>
                <flux:chart.tooltip.heading field="label" />
                @foreach ($series['labels'] as $field => $label)
                    <flux:chart.tooltip.value
                        :field="$field"
                        :label="__($label)"
                    />
                @endforeach
            </flux:chart.tooltip>
        </flux:chart>

        <x-stats.data-table
            :caption="$heading"
            :rows="$series['rows']"
            :columns="['label' => __('Period')] + $series['labels']"
        />

        @if ($note)
            <flux:text
                size="sm"
                class="mt-2"
            >{{ $note }}</flux:text>
        @endif
    @endif
</section>
