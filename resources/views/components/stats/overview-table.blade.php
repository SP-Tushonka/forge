@props(['rows', 'heading', 'nameLabel', 'sortBy', 'sortDirection', 'showParent' => false])

<section {{ $attributes->class('rounded-lg bg-gray-900 p-4 shadow-xl') }}>
    <flux:heading class="mb-3">
        {{ $heading }}
    </flux:heading>
    <flux:table>
        <flux:table.columns>
            <flux:table.column
                sortable
                :sorted="$sortBy === 'name'"
                :direction="$sortDirection"
                wire:click="sort('name')"
            >{{ $nameLabel }}</flux:table.column>
            @if ($showParent)
                <flux:table.column>{{ __('Mod') }}</flux:table.column>
            @endif
            <flux:table.column
                align="end"
                sortable
                :sorted="$sortBy === 'downloads'"
                :direction="$sortDirection"
                wire:click="sort('downloads')"
            >{{ __('Downloads') }}</flux:table.column>
            <flux:table.column align="end">{{ __('Change') }}</flux:table.column>
            <flux:table.column
                align="end"
                sortable
                :sorted="$sortBy === 'views'"
                :direction="$sortDirection"
                wire:click="sort('views')"
            >{{ __('Views') }}</flux:table.column>
            <flux:table.column align="end">{{ __('Change') }}</flux:table.column>
            <flux:table.column>{{ __('Trend') }}</flux:table.column>
        </flux:table.columns>
        <flux:table.rows>
            @foreach ($rows as $row)
                <flux:table.row :key="$row['url']">
                    <flux:table.cell>
                        <flux:link :href="$row['url']">{{ $row['name'] }}</flux:link>
                        @foreach ($row['badges'] as $badge)
                            <flux:badge
                                size="sm"
                                color="amber"
                                class="ms-2"
                            >{{ __($badge) }}</flux:badge>
                        @endforeach
                    </flux:table.cell>
                    @if ($showParent)
                        <flux:table.cell>
                            @if ($row['parent'])
                                <flux:link :href="$row['parent']['url']">{{ $row['parent']['name'] }}</flux:link>
                            @else
                                —
                            @endif
                        </flux:table.cell>
                    @endif
                    <flux:table.cell
                        align="end"
                        class="tabular-nums"
                    >{{ Number::format($row['downloads']) }}</flux:table.cell>
                    <flux:table.cell align="end">
                        <x-stats.change :change="$row['downloads_change']" />
                    </flux:table.cell>
                    <flux:table.cell
                        align="end"
                        class="tabular-nums"
                    >{{ Number::format($row['views']) }}</flux:table.cell>
                    <flux:table.cell align="end">
                        <x-stats.change :change="$row['views_change']" />
                    </flux:table.cell>
                    <flux:table.cell>
                        <flux:chart
                            :value="$row['trend']"
                            class="h-8 w-28"
                            :aria-label="__('Downloads trend for :name', ['name' => $row['name']])"
                        >
                            <flux:chart.svg gutter="0">
                                <flux:chart.line
                                    field="downloads"
                                    class="text-stats-downloads"
                                />
                            </flux:chart.svg>
                        </flux:chart>
                    </flux:table.cell>
                </flux:table.row>
            @endforeach
        </flux:table.rows>
    </flux:table>
</section>
