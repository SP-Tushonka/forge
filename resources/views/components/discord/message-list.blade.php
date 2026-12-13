@props(['messages', 'thread', 'previous' => null, 'atStart' => false, 'ownerIds' => [], 'timezone'])

@if ($atStart && $thread->has_starter_message && $messages->first()?->id !== $thread->id)
    <p class="py-2 pl-10 text-sm italic text-gray-500">{{ __('Original message was deleted') }}</p>
@endif

@foreach ($messages as $message)
    <x-discord.message
        :message="$message"
        :previous="$previous"
        :owner-ids="$ownerIds"
        :timezone="$timezone"
        :history-loading="$thread->backfilled_at === null"
    />
    @php($previous = $message)
@endforeach
