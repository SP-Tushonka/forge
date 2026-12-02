@props(['warning', 'detailed' => false, 'expired' => false])

@php
    $activeWarnings = $detailed ? ($warning->ban?->metas['active_warnings'] ?? null) : null;
    $banDuration = $activeWarnings ? \App\Models\UserWarning::banDurationFor((int) $activeWarnings) : null;
@endphp

<div class="flex flex-col gap-1 text-sm">
    <div class="flex flex-wrap items-center gap-x-2 text-xs text-gray-400">
        <span>{{ __('Issued :date', ['date' => $warning->created_at->format('M j, Y')]) }}</span>
        <span>&middot;</span>
        <span>
            {{ $expired
                ? __('Expired :date', ['date' => $warning->expires_at->format('M j, Y')])
                : __('Expires :date', ['date' => $warning->expires_at->format('M j, Y')]) }}
        </span>
        @if ($banDuration)
            <flux:badge
                size="sm"
                color="red"
            >{{ __('Triggered :length ban', ['length' => \App\Models\UserWarning::banLength($banDuration)]) }}</flux:badge>
        @endif
    </div>
    <div class="break-words">{{ $warning->user_message }}</div>
    @if ($detailed)
        <div class="break-words text-xs text-gray-400">
            <div>{{ __('By :name', ['name' => $warning->issuedBy?->name ?? __('Deleted user')]) }}</div>
            <div>{{ __('Reason: :reason', ['reason' => $warning->reason]) }}</div>
        </div>
    @endif
</div>
