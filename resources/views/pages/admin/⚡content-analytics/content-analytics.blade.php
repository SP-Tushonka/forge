@php
    $report = $this->report;
    $range = $this->filters->range;
    $sizeUnit = $report['size_unit'];
    $nothing = __('Nothing in this period.');
    $noSizes = __('No known file sizes in this period.');
    $isLong = $range->days > App\Support\DataTransferObjects\StatsRange::LABEL_YEAR_ABOVE_DAYS;
    $isMonthly = $range->grain === App\Enums\StatsGrain::Monthly;
    $axisFormat = $isMonthly || $isLong ? ['month' => 'short', 'year' => 'numeric'] : null;
    $axisLabel = match (true) {
        $isMonthly => 'M Y',
        $isLong => 'M j, Y',
        default => null,
    };
    // Up to six months, Flux puts its ticks a fixed number of days apart, which drifts into the wrong month.
    // Past a year its own ticks are right, and one for every month would crowd the axis.
    $axisInterval = $isMonthly && $range->days <= 365 ? 'month' : null;

    $metrics = [
        'downloads' => __('Downloads'),
        'uploads' => __('Uploads'),
        'views' => __('Views'),
        'size' => __('Size'),
    ];
    $metric = array_key_exists($metric, $metrics) ? $metric : 'downloads';

    $gapNote = __(
        'Days before that are empty because nothing was collected yet, not because nobody downloaded or visited.',
    );
    $metricSince = $report['since'][$metric] ?? null;
    $metricNote =
        $metricSince !== null && $metricSince > $range->start()->toDateString()
            ? __(':figures are recorded from :date.', ['figures' => $metrics[$metric], 'date' => $metricSince]) .
                ' ' .
                $gapNote
            : null;

    $uploadColors = [
        'updates' => ['text' => 'text-stats-updates', 'bg' => 'bg-stats-updates'],
        'new_mods' => ['text' => 'text-stats-new-mods', 'bg' => 'bg-stats-new-mods'],
        'new_addons' => ['text' => 'text-stats-new-addons', 'bg' => 'bg-stats-new-addons'],
    ];
    $lineColors = [
        'line1' => ['text' => 'text-stats-line-1', 'bg' => 'bg-stats-line-1'],
        'line2' => ['text' => 'text-stats-line-2', 'bg' => 'bg-stats-line-2'],
        'line3' => ['text' => 'text-stats-line-3', 'bg' => 'bg-stats-line-3'],
        'line4' => ['text' => 'text-stats-line-4', 'bg' => 'bg-stats-line-4'],
        'line5' => ['text' => 'text-stats-line-5', 'bg' => 'bg-stats-line-5'],
    ];
    $sizeColors = ['value' => ['text' => 'text-stats-size', 'bg' => 'bg-stats-size']];
@endphp

<x-slot:header>
    <h2 class="text-xl font-semibold leading-tight text-gray-200">
        {{ __('Content Analytics') }}
    </h2>
</x-slot>

<div class="max-w-page mx-auto space-y-4 px-4 pt-6 sm:px-6 sm:pt-0 lg:px-8">
    {{-- Not in the header slot: layout slots render outside the component root, where wire:model never binds. --}}
    <div class="flex flex-wrap items-center gap-3">
        <flux:radio.group
            wire:model.live="content"
            variant="segmented"
            size="sm"
            :aria-label="__('Content')"
        >
            <flux:radio
                value="all"
                :label="__('All')"
            />
            <flux:radio
                value="mod"
                :label="__('Mods')"
            />
            <flux:radio
                value="addon"
                :label="__('Addons')"
            />
        </flux:radio.group>

        <div class="w-44">
            <flux:select
                wire:model.live="line"
                variant="listbox"
                size="sm"
                :aria-label="__('SPT version')"
            >
                <flux:select.option value="all">{{ __('All SPT versions') }}</flux:select.option>
                @foreach ($this->lines as $sptLine)
                    <flux:select.option value="{{ App\Support\Stats\SptLine::slug($sptLine) }}">
                        {{ __(App\Support\Stats\SptLine::label($sptLine)) }}
                    </flux:select.option>
                @endforeach
            </flux:select>
        </div>

        <x-stats.controls
            :range="$range"
            :options="['7' => '7d', '30' => '30d', '90' => '90d', '120' => '120d', '365' => '1y', 'all' => __('All')]"
            :grains="App\Enums\StatsGrain::cases()"
            :allowed-grains="App\Support\DataTransferObjects\StatsRange::siteGrains($days)"
            class="lg:ms-auto"
        />
    </div>

    {{-- Livewire leaves the inside of a chart alone, so new filters need new charts to change their bars and axes. --}}
    <div
        wire:key="figures-{{ $this->filters->cacheKey() }}"
        class="space-y-4"
    >
        <x-stats.summary
            :tiles="$report['summary']"
            :columns="count($report['summary']) === 7 ? 'lg:grid-cols-4 xl:grid-cols-7' : 'xl:grid-cols-6'"
        />

        <x-stats.stacked-bars
            :heading="__('Uploads')"
            :series="$report['uploads']"
            :colors="$uploadColors"
            :axis-label="$axisLabel"
            :empty="$nothing"
        />

        <x-stats.traffic-chart
            :points="$report['traffic']"
            :since="$report['since']"
            :range="$range"
            :heading="__('Downloads & views')"
            :axis-format="$axisFormat"
            :axis-interval="$axisInterval"
            :releases="false"
            :gap-note="$gapNote"
        />

        @if ($report['addon_views_since'] !== null)
            <flux:text size="sm">
                {{ __('Addon page views are counted since :date.', ['date' => $report['addon_views_since']]) }}
            </flux:text>
        @endif

        @if ($report['by_line'] !== null)
            <section class="space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="flex items-center gap-1.5">
                        <flux:heading size="lg">{{ __('By SPT version') }}</flux:heading>
                        @if ($metric === 'views')
                            <x-stats.hint :text="__(
                                'A page view belongs to a mod or addon, not to a version, so it counts under the newest SPT version that item supported that day.',
                            )" />
                        @endif
                    </div>

                    <flux:radio.group
                        wire:model.live="metric"
                        variant="segmented"
                        size="sm"
                        :aria-label="__('Compare SPT versions by')"
                    >
                        @foreach ($metrics as $value => $label)
                            <flux:radio
                                value="{{ $value }}"
                                :label="$label"
                            />
                        @endforeach
                    </flux:radio.group>
                </div>

                <x-stats.stacked-bars
                    wire:key="by-line-{{ $metric }}"
                    :heading="$metric === 'size' ? __('Size (:unit)', ['unit' => $sizeUnit]) : $metrics[$metric]"
                    :series="$report['by_line'][$metric]"
                    :colors="$lineColors"
                    :axis-label="$axisLabel"
                    :note="$metricNote"
                    :empty="$metric === 'size' ? $noSizes : $nothing"
                    :unit="$metric === 'size' ? $sizeUnit : null"
                />
            </section>
        @endif

        <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
            <x-stats.stacked-bars
                :heading="__('Total size uploaded (:unit)', ['unit' => $sizeUnit])"
                :series="$report['total_size']"
                :colors="$sizeColors"
                :axis-label="$axisLabel"
                :empty="$noSizes"
                :legend="false"
                :unit="$sizeUnit"
            />
            <x-stats.stacked-bars
                :heading="__('Typical file size (MB)')"
                :series="$report['typical_size']"
                :colors="$sizeColors"
                :note="__('The median: half of the files are smaller, half are larger.')"
                :axis-label="$axisLabel"
                :empty="$noSizes"
                :legend="false"
                unit="MB"
            />
        </div>

        @if ($report['files_without_size'] > 0)
            <flux:text size="sm">
                {{ trans_choice('{1} 1 file in this period has no known size.|[2,*] :count files in this period have no known size.', $report['files_without_size'], ['count' => Number::format($report['files_without_size'])]) }}
            </flux:text>
        @endif
    </div>

    <livewire:admin.content-analytics-tables
        :kind="$this->filters->kind"
        :line="$this->filters->line"
        :days="$days"
        :key="implode('-', ['tables', $content, $line, $days])"
    />

    <x-stats.footer :since="$report['since']" />
</div>
