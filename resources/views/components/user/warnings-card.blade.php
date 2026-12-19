@props(['warnings', 'detailed' => false])

@php
    $active = $warnings->filter(fn($warning) => $warning->expires_at->isFuture());
    $past = $warnings->reject(fn($warning) => $warning->expires_at->isFuture());
@endphp

<div
    class="w-full rounded-xl bg-gray-900 p-4 text-gray-200 shadow-md shadow-gray-950 drop-shadow-xl"
    data-test="warnings-card"
>
    <div class="flex items-center justify-center gap-2">
        <h2 class="text-2xl">{{ __('Warnings') }}</h2>
        <flux:badge
            size="sm"
            color="amber"
        >{{ __(':count active', ['count' => $active->count()]) }}</flux:badge>
    </div>

    <div class="mt-3 flex flex-col gap-4">
        @foreach ($active as $warning)
            <x-user.warning-item
                :warning="$warning"
                :detailed="$detailed"
            />
        @endforeach
    </div>

    @if ($detailed && $past->isNotEmpty())
        <details class="mt-4">
            <summary class="cursor-pointer text-sm text-gray-400">
                {{ __('Past warnings (:count)', ['count' => $past->count()]) }}</summary>
            <div class="mt-3 flex flex-col gap-4">
                @foreach ($past as $warning)
                    <x-user.warning-item
                        :warning="$warning"
                        :detailed="true"
                        :expired="true"
                    />
                @endforeach
            </div>
        </details>
    @endif
</div>
