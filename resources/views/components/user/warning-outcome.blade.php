@props(['outcome'])

@php
    $ordinal = Illuminate\Support\Number::ordinal($outcome->activeWarnings);
@endphp

@if ($outcome->addsBan())
    <div class="rounded-lg border border-red-800 bg-red-900/20 p-4">
        <div class="flex items-start gap-3">
            <flux:icon
                name="exclamation-triangle"
                class="mt-0.5 h-5 w-5 flex-shrink-0 text-red-500"
            />
            <flux:text class="text-sm text-red-300">
                @if ($outcome->banEndsAt === null)
                    {{ __('This will be their :ordinal active warning. Confirming bans them permanently.', ['ordinal' => $ordinal]) }}
                @else
                    {{ __('This will be their :ordinal active warning. Confirming bans them :span, until :date.', ['ordinal' => $ordinal, 'span' => App\Models\UserWarning::banSpan($outcome->banDuration), 'date' => $outcome->banEndsAt->format('F j, Y')]) }}
                @endif
            </flux:text>
        </div>
    </div>
@elseif ($outcome->longerBanEndsAt !== null)
    <flux:text class="text-sm text-gray-300">
        {{ __('This will be their :ordinal active warning. They are already banned until :date, which is longer, so no new ban is added.', ['ordinal' => $ordinal, 'date' => $outcome->longerBanEndsAt->format('F j, Y')]) }}
    </flux:text>
@else
    <flux:text class="text-sm text-gray-300">
        {{ __('This will be their :ordinal active warning. No ban.', ['ordinal' => $ordinal]) }}
    </flux:text>
@endif
