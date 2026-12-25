@props(['tiles', 'columns' => 'lg:grid-cols-6'])

<div {{ $attributes->class(['grid grid-cols-2 gap-4 sm:grid-cols-3', $columns]) }}>
    @foreach ($tiles as $tile)
        <div
            class="rounded-lg bg-gray-900 p-4 shadow-xl"
            wire:key="tile-{{ $tile['key'] }}"
        >
            <div class="text-xs font-medium uppercase tracking-wide text-gray-400">
                {{ __($tile['label']) }}
                @isset($tile['hint'])
                    <x-stats.hint :text="__($tile['hint'])" />
                @endisset
            </div>
            <div class="mt-1 text-2xl font-semibold tabular-nums text-gray-100">
                {{ $tile['display'] ?? Number::format($tile['total']) }}
            </div>
            <x-stats.change
                :change="$tile['change']"
                class="mt-1"
            />
        </div>
    @endforeach
</div>
