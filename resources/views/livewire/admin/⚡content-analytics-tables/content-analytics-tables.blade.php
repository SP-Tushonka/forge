@php
    $tables = $this->tables;
    $rangeDays = $this->filters->range->days;
    $covers = fn(int $days): ?string => $days < $rangeDays
        ? __('Covers the last :days days.', ['days' => $days])
        : null;
    $joined = fn(?string ...$notes): string => implode(' ', array_filter($notes));

    $window = $covers($tables['window_days']);
    $categoriesWindow =
        min($tables['window_days'], $tables['views_window_days']) < $rangeDays
            ? __('Downloads cover the last :downloads days, views the last :views days.', [
                'downloads' => $tables['window_days'],
                'views' => $tables['views_window_days'],
            ])
            : null;
    $showKind = $kind === null;
    $rising = $tables['fastest_rising'];
@endphp

<div class="space-y-4">
    @if ($line !== null)
        <flux:text size="sm">
            {{ __('Downloads count under the newest SPT version each file version supports, so these figures are approximate.') }}
        </flux:text>
    @endif

    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
        @if ($tables['categories'] !== null)
            <section class="rounded-lg bg-gray-900 p-4 shadow-xl">
                <flux:heading class="mb-3">{{ __('Categories') }}</flux:heading>

                @if ($note = $joined($showKind ? __('Mods only.') : null, $categoriesWindow))
                    <flux:text
                        size="sm"
                        class="mb-3"
                    >{{ $note }}</flux:text>
                @endif

                @if ($tables['categories'] === [])
                    <flux:text>{{ __('Nothing in this period.') }}</flux:text>
                @else
                    <flux:table class="max-sm:[&_:is(td,th)]:px-1.5">
                        <flux:table.columns>
                            <flux:table.column>{{ __('Category') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Uploads') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Downloads') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Views') }}</flux:table.column>
                        </flux:table.columns>
                        <flux:table.rows>
                            @foreach ($tables['categories'] as $category)
                                <flux:table.row :key="$category['title']">
                                    <flux:table.cell class="whitespace-normal">{{ __($category['title']) }}
                                    </flux:table.cell>
                                    @foreach (['uploads', 'downloads', 'views'] as $figure)
                                        <flux:table.cell
                                            align="end"
                                            class="tabular-nums"
                                        >{{ Number::format($category[$figure]) }}</flux:table.cell>
                                    @endforeach
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                @endif
            </section>
        @endif

        <x-stats.countries
            :countries="$tables['countries']"
            :note="$joined($line === null ? null : __('Covers all SPT versions.'), $window)"
            :class="$tables['categories'] === null ? 'lg:col-span-2' : ''"
        />

        <x-stats.top-list
            :heading="__('Most downloaded')"
            :rows="$tables['most_downloaded']"
            :value-label="__('Downloads')"
            :note="$window"
            :show-kind="$showKind"
        />

        <x-stats.top-list
            :heading="__('Most viewed')"
            :rows="$tables['most_viewed']"
            :value-label="__('Views')"
            :note="$covers($tables['views_window_days'])"
            :show-kind="$showKind"
        />

        <x-stats.top-list
            :heading="__('Fastest rising')"
            :rows="$rising ?? []"
            :value-label="__('Gained')"
            :note="$rising === null
                ? null
                : __('Downloads gained over the last :days days, compared with the same time before.', [
                    'days' => $tables['rising_days'],
                ])"
            :empty="$rising === null ? __('Not enough history to compare yet.') : null"
            :show-kind="$showKind"
        />

        <x-stats.top-list
            :heading="__('Largest files')"
            :rows="$tables['largest_files']"
            :value-label="__('Size')"
            :show-kind="$showKind"
            file-size
        />
    </div>

    <flux:text size="sm">
        {{ __('These lists only include content that still exists, so they can add up to less than the totals above.') }}
    </flux:text>
</div>
