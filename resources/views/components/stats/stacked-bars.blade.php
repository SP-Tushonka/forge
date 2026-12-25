@props([
    'heading',
    'series',
    'colors' => null,
    'note' => null,
    'axisLabel' => null,
    'empty' => null,
    'legend' => true,
    'unit' => null,
])

@php
    $older = ['text' => 'text-stats-older', 'bg' => 'bg-stats-older'];
    $colors ??= [
        'v1' => ['text' => 'text-stats-version-1', 'bg' => 'bg-stats-version-1'],
        'v2' => ['text' => 'text-stats-version-2', 'bg' => 'bg-stats-version-2'],
        'v3' => ['text' => 'text-stats-version-3', 'bg' => 'bg-stats-version-3'],
        'v4' => ['text' => 'text-stats-version-4', 'bg' => 'bg-stats-version-4'],
        'v5' => ['text' => 'text-stats-version-5', 'bg' => 'bg-stats-version-5'],
    ];

    $points = $series['rows'];
    $tooltipField = fn(string $field): string => $unit === null ? $field : $field . '_text';

    // Flux writes nothing for null in a tooltip, so a plain suffix would leave the unit on its own.
    if ($unit !== null) {
        $points = array_map(
            fn(array $row): array => [
                ...$row,
                ...Arr::mapWithKeys(
                    $series['labels'],
                    fn(string $label, string $field): array => [
                        $tooltipField($field) =>
                            $row[$field] === null ? '—' : Number::format($row[$field], maxPrecision: 2) . ' ' . $unit,
                    ],
                ),
            ],
            $points,
        );
    }

    // On a date axis Flux works out a bar's slot from its date, so over long ranges two bars can land on the same one,
    // and monthly bars can get the label of another month. A text axis gives every bar its own slot and label.
    $textAxis = $axisLabel !== null;

    if ($textAxis) {
        $points = array_map(
            fn(array $row): array => [...$row, 'axis' => Date::parse($row['date'])->format($axisLabel)],
            $points,
        );
    }
@endphp

<section {{ $attributes->class('rounded-lg bg-gray-900 p-4 shadow-xl') }}>
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
        <flux:heading>{{ $heading }}</flux:heading>
        @if ($legend)
            <div class="flex flex-wrap gap-4">
                @foreach ($series['labels'] as $field => $label)
                    <flux:chart.legend :label="__($label)">
                        <flux:chart.legend.indicator :class="($colors[$field] ?? $older)['bg']" />
                    </flux:chart.legend>
                @endforeach
            </div>
        @endif
    </div>

    @if ($series['labels'] === [])
        <flux:text>{{ $empty ?? __('No downloads in this period.') }}</flux:text>
    @else
        <flux:chart
            :value="$points"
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
                    :field="$textAxis ? 'axis' : 'date'"
                    :format="$textAxis ? null : ['month' => 'short', 'day' => 'numeric']"
                    :scale="$textAxis ? 'categorical' : null"
                    :tick-count="$textAxis ? 4 : null"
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
                        :field="$tooltipField($field)"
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
