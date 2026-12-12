@props(['action'])

@php
    $badgeColor = match (true) {
        str_contains($action->event_name, 'ban') => 'red',
        str_contains($action->event_name, 'unban') => 'green',
        str_contains($action->event_name, 'disable') => 'amber',
        str_contains($action->event_name, 'enable') => 'green',
        str_contains($action->event_name, 'delete') => 'red',
        str_contains($action->event_name, 'feature') => 'sky',
        str_contains($action->event_name, 'publish') => 'green',
        default => 'gray',
    };
    $label = \App\Enums\TrackingEventType::tryFrom($action->event_name)?->label() ?? $action->event_name;
@endphp

<tr class="hover:bg-gray-700">
    {{-- Action Type --}}
    <td class="whitespace-nowrap px-4 py-4">
        <div class="flex items-center gap-2">
            <flux:badge
                color="{{ $badgeColor }}"
                size="sm"
            >
                {{ $label }}
            </flux:badge>
        </div>
    </td>

    {{-- Target --}}
    <td class="px-4 py-4">
        @if ($action->visitable)
            @if ($action->visitable instanceof \App\Models\User)
                {{-- User Target --}}
                <div class="flex items-center gap-2">
                    <flux:avatar
                        circle
                        src="{{ $action->visitable->profile_photo_url }}"
                        color="auto"
                        color:seed="{{ $action->visitable->id }}"
                        size="xs"
                    />
                    <div class="flex min-w-0 flex-col">
                        <a
                            href="{{ $action->visitable->profile_url }}"
                            class="truncate text-sm font-medium text-gray-100 underline hover:text-gray-300"
                            wire:navigate
                        >
                            {{ $action->visitable->name }}
                        </a>
                        <span class="text-xs text-gray-400">
                            User ID: {{ $action->visitable->id }}
                        </span>
                    </div>
                </div>
            @elseif ($action->visitable instanceof \App\Models\Mod)
                {{-- Mod Target --}}
                <div class="flex min-w-0 flex-col">
                    <a
                        href="{{ route('mod.show', ['modId' => $action->visitable->id, 'slug' => $action->visitable->slug]) }}"
                        class="max-w-48 truncate text-sm font-medium text-gray-100 underline hover:text-gray-300"
                        wire:navigate
                    >
                        {{ $action->visitable->name }}
                    </a>
                    @if ($action->visitable->owner)
                        <span class="text-xs text-gray-400">
                            by
                            <a
                                href="{{ $action->visitable->owner->profile_url }}"
                                class="underline hover:text-gray-300"
                                wire:navigate
                            >{{ $action->visitable->owner->name }}</a>
                        </span>
                    @endif
                </div>
            @elseif ($action->visitable instanceof \App\Models\Addon)
                {{-- Addon Target --}}
                <div class="flex min-w-0 flex-col">
                    <a
                        href="{{ route('addon.show', ['addonId' => $action->visitable->id, 'slug' => $action->visitable->slug]) }}"
                        class="max-w-48 truncate text-sm font-medium text-gray-100 underline hover:text-gray-300"
                        wire:navigate
                    >
                        {{ $action->visitable->name }}
                    </a>
                    @if ($action->visitable->owner)
                        <span class="text-xs text-gray-400">
                            by
                            <a
                                href="{{ $action->visitable->owner->profile_url }}"
                                class="underline hover:text-gray-300"
                                wire:navigate
                            >{{ $action->visitable->owner->name }}</a>
                        </span>
                    @endif
                </div>
            @elseif ($action->visitable instanceof \App\Models\ModVersion)
                {{-- Mod Version Target --}}
                <div class="flex min-w-0 flex-col">
                    <span class="text-sm font-medium text-gray-100">
                        v{{ $action->visitable->version }}
                    </span>
                    @if ($action->visitable->mod)
                        <a
                            href="{{ route('mod.show', ['modId' => $action->visitable->mod->id, 'slug' => $action->visitable->mod->slug]) }}"
                            class="max-w-48 truncate text-xs text-gray-400 underline hover:text-gray-300"
                            wire:navigate
                        >
                            {{ $action->visitable->mod->name }}
                        </a>
                        @if ($action->visitable->mod->owner)
                            <span class="text-xs text-gray-500">
                                by
                                <a
                                    href="{{ $action->visitable->mod->owner->profile_url }}"
                                    class="underline hover:text-gray-400"
                                    wire:navigate
                                >{{ $action->visitable->mod->owner->name }}</a>
                            </span>
                        @endif
                    @endif
                </div>
            @elseif ($action->visitable instanceof \App\Models\ModVersionBuild)
                {{-- Mod Build Target --}}
                @php($buildMod = $action->visitable->modVersion?->mod)
                <div class="flex min-w-0 flex-col">
                    <span class="text-sm font-medium text-gray-100">
                        v{{ $action->visitable->modVersion?->version }} ({{ $action->visitable->label() }})
                    </span>
                    @if ($buildMod)
                        <a
                            href="{{ route('mod.show', ['modId' => $buildMod->id, 'slug' => $buildMod->slug]) }}"
                            class="max-w-48 truncate text-xs text-gray-400 underline hover:text-gray-300"
                            wire:navigate
                        >
                            {{ $buildMod->name }}
                        </a>
                        @if ($buildMod->owner)
                            <span class="text-xs text-gray-500">
                                by
                                <a
                                    href="{{ $buildMod->owner->profile_url }}"
                                    class="underline hover:text-gray-400"
                                    wire:navigate
                                >{{ $buildMod->owner->name }}</a>
                            </span>
                        @endif
                    @endif
                </div>
            @elseif ($action->visitable instanceof \App\Models\AddonVersion)
                {{-- Addon Version Target --}}
                <div class="flex min-w-0 flex-col">
                    <span class="text-sm font-medium text-gray-100">
                        v{{ $action->visitable->version }}
                    </span>
                    @if ($action->visitable->addon)
                        <a
                            href="{{ route('addon.show', ['addonId' => $action->visitable->addon->id, 'slug' => $action->visitable->addon->slug]) }}"
                            class="max-w-48 truncate text-xs text-gray-400 underline hover:text-gray-300"
                            wire:navigate
                        >
                            {{ $action->visitable->addon->name }}
                        </a>
                        @if ($action->visitable->addon->owner)
                            <span class="text-xs text-gray-500">
                                by
                                <a
                                    href="{{ $action->visitable->addon->owner->profile_url }}"
                                    class="underline hover:text-gray-400"
                                    wire:navigate
                                >{{ $action->visitable->addon->owner->name }}</a>
                            </span>
                        @endif
                    @endif
                </div>
            @elseif ($action->visitable instanceof \App\Models\Comment)
                {{-- Comment Target --}}
                <div class="flex min-w-0 flex-col">
                    @if ($action->visitable->getUrl())
                        <a
                            href="{{ $action->visitable->getUrl() }}"
                            class="max-w-48 truncate text-sm font-medium text-gray-100 underline hover:text-gray-300"
                            wire:navigate
                        >
                            "{{ \Illuminate\Support\Str::limit(strip_tags($action->visitable->body), 50) }}"
                        </a>
                    @else
                        <p class="max-w-48 truncate text-sm text-gray-300">
                            "{{ \Illuminate\Support\Str::limit(strip_tags($action->visitable->body), 50) }}"
                        </p>
                    @endif
                    @if ($action->visitable->user)
                        <span class="text-xs text-gray-400">
                            by
                            <a
                                href="{{ $action->visitable->user->profile_url }}"
                                class="underline hover:text-gray-300"
                                wire:navigate
                            >{{ $action->visitable->user->name }}</a>
                        </span>
                    @endif
                </div>
            @else
                {{-- Unknown Target Type --}}
                <span class="text-sm italic text-gray-400">
                    {{ class_basename($action->visitable) }}
                </span>
            @endif
        @else
            <span class="text-sm italic text-gray-500">Removed</span>
        @endif
        @foreach ($action->moderatorMessages as $message)
            <div>
                <flux:link
                    href="{{ route('moderator-chat', $message->conversation->hash_id) }}"
                    class="text-xs"
                    wire:navigate
                >
                    Chat with {{ $message->conversation->moderatorChatUser()->name }}
                </flux:link>
            </div>
        @endforeach
    </td>

    {{-- Reason --}}
    <td class="px-4 py-4">
        @if ($action->reason)
            <p class="max-w-xs text-sm text-gray-300">
                {{ \Illuminate\Support\Str::limit($action->reason, 100) }}
            </p>
        @else
            <span class="text-sm text-gray-500">-</span>
        @endif
    </td>

    {{-- Moderator --}}
    <td class="whitespace-nowrap px-4 py-4">
        @if ($action->user)
            <div class="flex items-center gap-2">
                <flux:avatar
                    circle
                    src="{{ $action->user->profile_photo_url }}"
                    size="xs"
                />
                <div>
                    <a
                        href="{{ $action->user->profile_url }}"
                        class="text-sm font-medium underline hover:text-gray-300"
                        wire:navigate
                    >
                        {{ $action->user->name }}
                    </a>
                </div>
            </div>
        @else
            <span class="text-sm italic text-gray-500">System</span>
        @endif
    </td>

    {{-- Linked Reports --}}
    <td class="px-4 py-4">
        @if ($action->reports->isNotEmpty())
            <div class="flex flex-wrap gap-1">
                @foreach ($action->reports->take(3) as $report)
                    <flux:tooltip>
                        <flux:badge
                            color="sky"
                            size="sm"
                        >
                            #{{ $report->id }}
                        </flux:badge>
                        <flux:tooltip.content>
                            <div class="text-sm">
                                <div>Reported by:
                                    {{ $report->reporter?->name ?? 'Unknown' }}</div>
                                <div>Reason: {{ $report->reason->label() }}</div>
                            </div>
                        </flux:tooltip.content>
                    </flux:tooltip>
                @endforeach
                @if ($action->reports->count() > 3)
                    <flux:badge
                        color="gray"
                        size="sm"
                    >
                        +{{ $action->reports->count() - 3 }}
                    </flux:badge>
                @endif
            </div>
        @else
            <span class="text-sm text-gray-500">-</span>
        @endif
    </td>

    {{-- Date --}}
    <td class="whitespace-nowrap px-4 py-4">
        <div class="text-sm text-gray-100">
            {{ $action->created_at->format('M j, Y') }}
        </div>
        <div class="text-xs text-gray-400">
            {{ $action->created_at->format('g:i A') }}
        </div>
        <div class="text-xs text-gray-500">
            {{ $action->created_at->diffForHumans() }}
        </div>
    </td>

    @isset($actions)
        <td class="whitespace-nowrap px-4 py-4">
            <div class="flex items-center justify-center">
                {{ $actions }}
            </div>
        </td>
    @endisset
</tr>
