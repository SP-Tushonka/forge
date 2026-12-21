@props(['points'])

@php
    $engagementSeries = [
        'reactions' => ['label' => __('Reactions'), 'text' => 'text-stats-reactions', 'bg' => 'bg-stats-reactions'],
        'comments' => ['label' => __('Comments'), 'text' => 'text-stats-comments', 'bg' => 'bg-stats-comments'],
        'endorsements' => [
            'label' => __('Endorsements'),
            'text' => 'text-stats-endorsements',
            'bg' => 'bg-stats-endorsements',
        ],
        'list_saves' => ['label' => __('List saves'), 'text' => 'text-stats-list-saves', 'bg' => 'bg-stats-list-saves'],
    ];
@endphp

<section {{ $attributes->class('rounded-lg bg-gray-900 p-4 shadow-xl') }}>
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
        <flux:heading>{{ __('Engagement') }}</flux:heading>
        <div class="flex flex-wrap gap-4">
            @foreach ($engagementSeries as $series)
                <flux:chart.legend :label="$series['label']">
                    <flux:chart.legend.indicator :class="$series['bg']" />
                </flux:chart.legend>
            @endforeach
        </div>
    </div>

    <flux:chart
        :value="$points"
        class="aspect-[2/1]"
    >
        <flux:chart.svg>
            {{-- Straight segments: smoothing small integer counts overshoots below zero. --}}
            @foreach ($engagementSeries as $field => $series)
                <flux:chart.line
                    :field="$field"
                    :class="$series['text']"
                    curve="none"
                />
            @endforeach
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
        <flux:chart.cursor />
        <flux:chart.tooltip>
            <flux:chart.tooltip.heading field="label" />
            @foreach ($engagementSeries as $field => $series)
                <flux:chart.tooltip.value
                    :field="$field"
                    :label="$series['label']"
                />
            @endforeach
        </flux:chart.tooltip>
    </flux:chart>

    <x-stats.data-table
        :caption="__('Engagement')"
        :rows="$points"
        :columns="['label' => __('Period')] +
            array_map(fn(array $series): string => $series['label'], $engagementSeries)"
    />
</section>
