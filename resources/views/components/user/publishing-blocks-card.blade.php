@props(['blocks', 'detailed' => false])

<div
    class="flex w-full flex-col gap-4 rounded-xl bg-gray-900 p-4 text-gray-200 shadow-md shadow-gray-950 drop-shadow-xl"
    data-test="publishing-blocks-card"
>
    @foreach ($blocks as $block)
        <div class="flex flex-col gap-1 text-sm">
            <h2 class="text-center text-xl">
                {{ $detailed
                    ? __('Blocked from :subjects', ['subjects' => $block->kind->noun()])
                    : __("You're blocked from :subjects", ['subjects' => $block->kind->noun()]) }}
            </h2>

            @if ($detailed)
                <div class="break-words text-xs text-gray-400">
                    <div>
                        {{ __('Since :date, by :name', ['date' => $block->created_at->format('M j, Y'), 'name' => $block->blockedBy?->name ?? __('Deleted user')]) }}
                    </div>
                    <div>{{ __('Reason: :reason', ['reason' => $block->reason]) }}</div>
                </div>
            @else
                <div>
                    {{ __('Since :date.', ['date' => $block->created_at->format('M j, Y')]) }}
                    {{ __('Your') }}
                    <a
                        href="{{ route('chat') }}"
                        class="underline hover:text-white"
                        wire:navigate
                    >{{ __('Moderator chat') }}</a>
                    {{ __('has the details.') }}
                </div>
            @endif
        </div>
    @endforeach
</div>
