@blaze

@props([
    'mod',
    'version',
    'section' => 'default',
    'homepageFeatured' => false,
    'placeholderBg' => 'bg-gray-800',
    'showActions' => null,
    'eager' => false,
    'favouritesCount' => null,
    'endorsementsCount' => null,
    'reactionCounts' => [],
    'reactionWhitelist' => null,
])

@php($canSeeActions = auth()->user()?->isModOrAdmin() || CachedGate::allows('viewActions', $mod))

<div {{ $attributes->merge(['class' => 'mod-list-component relative isolate mx-auto max-w-2xl h-full w-full']) }}>

    <livewire:ribbon.mod
        wire:key="mod-card-ribbon-{{ $section }}-{{ $mod->id }}"
        :mod-id="$mod->id"
        :disabled="$mod->disabled"
        :published-at="$mod->published_at?->toISOString()"
        :featured="$mod->featured"
        :homepage-featured="$homepageFeatured"
        :publicly-visible="$mod->publiclyVisibleWithoutQuery()"
        :can-see-warnings="auth()->user()?->isModOrAdmin() || $mod->isCollaborator(auth()->user())"
    />

    <a
        href="{{ $mod->detail_url }}"
        wire:navigate
        class="@container group flex h-full w-full flex-col overflow-hidden rounded-xl bg-gray-950 shadow-md shadow-gray-950 drop-shadow-2xl hover:bg-black"
    >
        <div class="@lg:flex-1 flex flex-row">
            <div class="@lg:m-4 relative m-3 mr-0 shrink-0 rounded-lg">
                {{-- Default stripe background --}}
                <div
                    class="absolute inset-0 rounded-lg bg-[repeating-linear-gradient(45deg,#020509,#020509_4px,#030712_4px,#030712_8px)] transition-opacity duration-200 group-hover:opacity-0">
                </div>
                {{-- Hover stripe background --}}
                <div
                    class="absolute inset-0 rounded-lg bg-[repeating-linear-gradient(45deg,#000000,#000000_4px,#010203_4px,#010203_8px)] opacity-0 transition-opacity duration-200 group-hover:opacity-100">
                </div>
                {{-- Thumbnail content --}}
                <div class="relative overflow-hidden rounded-t-lg">
                    @if ($mod->thumbnail)
                        <img
                            src="{{ $mod->thumbnailUrl }}"
                            @if ($mod->thumbnailSrcset) srcset="{{ $mod->thumbnailSrcset }}"
                                sizes="(min-width: 1024px) 12rem, 8rem" @endif
                            alt="{{ $mod->name }}"
                            width="192"
                            height="192"
                            loading="{{ $eager ? 'eager' : 'lazy' }}"
                            decoding="async"
                            class="@lg:size-48 size-32 transform object-cover transition-transform duration-200 group-hover:scale-105"
                        >
                    @else
                        <div class="@lg:size-48 flex size-32 items-center justify-center">
                            <flux:icon.cube-transparent class="@lg:size-24 size-16 text-gray-600" />
                        </div>
                    @endif
                </div>
            </div>

            <div class="@lg:p-4 @lg:pl-0 @lg:justify-between flex w-full flex-col p-3">
                <div class="@lg:pb-3">
                    <h3 @class([
                        'text-lg leading-tight font-medium text-white',
                        'pr-10 lg:pr-12' => $showActions ?? $canSeeActions,
                    ])>
                        <span class="group-hover:underline">{{ $mod->name }}</span>
                        @if ($version)
                            <span class="text-nowrap font-light text-gray-400">
                                {{ $version->version }}
                            </span>
                        @endif
                    </h3>
                    <p class="@lg:mt-0 @lg:mb-2 mt-0.5 text-sm italic text-gray-200 no-underline">
                        {{ __('Created by :owner', ['owner' => $mod->owner?->name ?? '']) }}
                    </p>
                    @php($isLegacy = $version && $version->spt_version_constraint === '')
                    @php($lastDownload = \App\Support\LastDownloads::forMod($mod->id))
                    @php($updateAvailable = \App\Support\LastDownloads::updateAvailable($lastDownload, $version))
                    @php($updatedAt = $version?->latest_build_at ?? $version?->created_at)
                    @if ($version?->latestSptVersion || $isLegacy || $lastDownload || $updatedAt)
                        <div class="@lg:mt-0 @lg:mb-2 mt-1.5 flex flex-wrap items-center gap-1.5">
                            @if ($version?->latestSptVersion)
                                <p
                                    class="badge-version {{ $version->latestSptVersion->color_class }} inline-flex items-center text-nowrap rounded-md px-2 py-1 text-xs font-medium">
                                    {{ $version->latestSptVersion->version_formatted }}
                                </p>
                            @elseif ($isLegacy)
                                <p
                                    class="badge-version gray inline-flex items-center text-nowrap rounded-md px-2 py-1 text-xs font-medium">
                                    {{ __('Legacy SPT Version') }}
                                </p>
                            @endif
                            @if ($lastDownload)
                                <flux:tooltip position="bottom">
                                    <span
                                        @class([
                                            'inline-flex items-center gap-1 text-nowrap rounded-md px-2 py-1 text-xs font-medium ring-1 ring-inset',
                                            'bg-cyan-950/70 text-cyan-200 ring-cyan-800/60' => $updateAvailable,
                                            'bg-emerald-950/60 text-emerald-300 ring-emerald-800/60' => ! $updateAvailable,
                                        ])
                                    >
                                        @if ($updateAvailable)
                                            <flux:icon.arrow-path class="size-3.5" />
                                            {{ __('Update') }}
                                        @else
                                            <flux:icon.check class="size-3.5" />
                                            {{ __('Downloaded') }}
                                        @endif
                                    </span>

                                    <flux:tooltip.content class="space-y-0.5 text-left">
                                        @if ($updateAvailable)
                                            <p class="font-semibold text-cyan-300">{{ __('Update available') }}</p>
                                            <p>{{ __('You have v:old, v:new is out', ['old' => $lastDownload->version, 'new' => $version?->version]) }}</p>
                                        @else
                                            <p class="font-semibold text-emerald-300">{{ __('You have the latest version') }}</p>
                                        @endif
                                        <p class="text-zinc-400">
                                            {{ __('Downloaded v:version on :date', ['version' => $lastDownload->version, 'date' => $lastDownload->downloaded_at->format('M j, Y')]) }}
                                        </p>
                                    </flux:tooltip.content>
                                </flux:tooltip>
                            @endif
                            @if ($updatedAt)
                                <flux:tooltip position="bottom">
                                    <time
                                        datetime="{{ $updatedAt->toIso8601String() }}"
                                        class="inline-flex items-center gap-1 text-nowrap py-1 text-xs text-gray-400"
                                        data-test="mod-card-updated-{{ $mod->id }}"
                                    >
                                        <flux:icon.clock class="size-3.5" />
                                        {{ __('Updated :ago', ['ago' => $updatedAt->diffForHumans(['options' => \Carbon\CarbonInterface::ROUND])]) }}
                                    </time>

                                    <flux:tooltip.content class="space-y-0.5 text-left">
                                        <p class="font-semibold">
                                            @if ($version->created_at && $updatedAt->gt($version->created_at))
                                                {{ __('Version :version updated', ['version' => $version->version]) }}
                                            @else
                                                {{ __('Version :version uploaded', ['version' => $version->version]) }}
                                            @endif
                                        </p>
                                        <p class="text-zinc-400">
                                            {{ $updatedAt->copy()->setTimezone(\App\Support\Timezone::resolve(auth()->user()?->timezone))->format('l, F j, Y \a\t g:i A T') }}
                                        </p>
                                    </flux:tooltip.content>
                                </flux:tooltip>
                            @endif
                        </div>
                    @endif
                    {{-- Description: hidden at small, shown at @lg --}}
                    <p class="@lg:block hidden text-gray-300">
                        {{ Str::limit($mod->teaser) }}
                    </p>
                </div>

                <div class="@lg:mt-0 mt-2 text-sm text-gray-300">
                    <div class="flex w-full items-center text-sm">
                        @if ($favouritesCount !== null)
                            <div class="flex w-full items-center">
                                <div
                                    class="flex items-center gap-1"
                                    title="{{ Number::format($favouritesCount) }} {{ __(Str::plural('Favourite', $favouritesCount)) }}"
                                >
                                    <flux:icon.heart class="size-5 group-hover:hidden" />
                                    <flux:icon.heart
                                        variant="solid"
                                        class="hidden size-5 text-rose-500 group-hover:block"
                                    />
                                    <span class="pt-0.5">{{ Number::format($favouritesCount) }}</span>
                                </div>
                            </div>
                        @endif
                        <div class="ml-auto flex shrink-0 items-center justify-end gap-3">
                            <x-reaction-summary
                                :reactable-id="$mod->id"
                                :counts="$reactionCounts"
                                :whitelist="$reactionWhitelist"
                            />
                            @if ($endorsementsCount !== null)
                                <div
                                    class="flex items-center gap-1"
                                    title="{{ Number::format($endorsementsCount) }} {{ __(Str::plural('Endorsement', $endorsementsCount)) }}"
                                >
                                    <span class="pt-0.5">{{ Number::format($endorsementsCount) }}</span>
                                    <flux:icon.hand-thumb-up class="size-5" />
                                </div>
                            @endif
                            <div class="flex items-center gap-1">
                                <span
                                    class="pt-0.5"
                                    title="{{ Number::format($mod->downloads) }} {{ __(Str::plural('Download', $mod->downloads)) }}"
                                >
                                    {{ Number::downloads($mod->downloads) }}
                                </span>
                                <flux:icon.arrow-down-tray class="size-5" />
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Description: shown at small breakpoint only, full width below thumbnail row --}}
        <div class="@lg:hidden px-3 pb-3">
            <p class="text-gray-300">
                {{ Str::limit($mod->teaser) }}
            </p>
        </div>
    </a>

    @if ($canSeeActions)
        <livewire:mod.action
            wire:key="mod-action-{{ $section }}-{{ $mod->id }}"
            :mod-id="$mod->id"
            :mod-name="$mod->name"
            :mod-featured="(bool) $mod->featured"
            :mod-disabled="(bool) $mod->disabled"
            :mod-published="(bool) $mod->published_at && $mod->published_at <= now()"
            :homepage-featured="$homepageFeatured"
        />
    @endif
</div>
