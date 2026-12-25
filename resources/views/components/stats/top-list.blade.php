@props(['heading', 'rows', 'valueLabel', 'note' => null, 'empty' => null, 'fileSize' => false, 'showKind' => false])

<section {{ $attributes->class('rounded-lg bg-gray-900 p-4 shadow-xl') }}>
    <flux:heading class="mb-3">{{ $heading }}</flux:heading>

    @if ($note)
        <flux:text
            size="sm"
            class="mb-3"
        >{{ $note }}</flux:text>
    @endif

    @if ($rows === [])
        <flux:text>{{ $empty ?? __('Nothing in this period.') }}</flux:text>
    @else
        {{-- The fixed width is what makes long names truncate: without it the table grows to fit them. --}}
        <flux:table class="w-full">
            <flux:table.columns>
                <flux:table.column>{{ __('Name') }}</flux:table.column>
                <flux:table.column
                    align="end"
                    class="w-28"
                >{{ $valueLabel }}</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @foreach ($rows as $row)
                    <flux:table.row :key="$row['url']">
                        <flux:table.cell>
                            <div class="flex flex-wrap items-center gap-x-2 gap-y-1 sm:flex-nowrap">
                                {{-- The bottom padding keeps truncate from cutting off the underline. --}}
                                <flux:link
                                    :href="$row['url']"
                                    class="-mb-0.5 max-w-full truncate pb-0.5"
                                >{{ $row['name'] }}</flux:link>
                                @if ($row['detail'] !== null)
                                    <span class="shrink-0 text-xs text-gray-400">{{ $row['detail'] }}</span>
                                @endif
                                @if ($showKind && $row['kind'] === App\Enums\StatsSubject::Addon->value)
                                    <flux:badge
                                        size="sm"
                                        color="zinc"
                                        class="shrink-0"
                                    >{{ __('Addon') }}</flux:badge>
                                @endif
                                @foreach ($row['badges'] as $badge)
                                    <flux:badge
                                        size="sm"
                                        color="amber"
                                        class="shrink-0"
                                    >{{ __($badge) }}</flux:badge>
                                @endforeach
                            </div>
                        </flux:table.cell>
                        <flux:table.cell
                            align="end"
                            class="tabular-nums"
                        >{{ $fileSize ? Number::fileSize($row['value'], precision: 1) : Number::format($row['value']) }}
                        </flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    @endif
</section>
