@props(['since'])

<flux:text
    size="sm"
    class="pb-6 text-center"
>
    {{ __('All times are UTC.') }}
    @if ($since['downloads'])
        {{ __('Downloads counted since :date.', ['date' => $since['downloads']]) }}
    @endif
    @if ($since['views'])
        {{ __('Page views counted since :date.', ['date' => $since['views']]) }}
    @endif
</flux:text>
