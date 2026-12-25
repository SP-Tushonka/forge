@props(['countries', 'note' => null])

<section {{ $attributes->class('rounded-lg bg-gray-900 p-4 shadow-xl') }}>
    <flux:heading class="mb-3">{{ __('Top countries (downloads)') }}</flux:heading>

    @if ($note)
        <flux:text
            size="sm"
            class="mb-3"
        >{{ $note }}</flux:text>
    @endif

    @if ($countries === [])
        <flux:text>{{ __('No downloads in this period.') }}</flux:text>
    @else
        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Country') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Downloads') }}</flux:table.column>
                <flux:table.column class="w-1/3">{{ __('Share') }}</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @foreach ($countries as $country)
                    <flux:table.row :key="$country['code']">
                        <flux:table.cell>{{ __($country['label']) }}</flux:table.cell>
                        <flux:table.cell
                            align="end"
                            class="tabular-nums"
                        >{{ Number::format($country['downloads']) }}</flux:table.cell>
                        <flux:table.cell>
                            <div class="flex items-center gap-2">
                                <flux:progress
                                    :value="$country['share']"
                                    class="[--flux-progress-color:var(--color-stats-downloads)]"
                                />
                                <span class="w-12 text-end text-xs tabular-nums text-gray-400">
                                    {{ Number::format($country['share'], maxPrecision: 1) }}%
                                </span>
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    @endif
</section>
