<x-slot:title>
    {!! __(':mod - Mod Details - The Forge', ['mod' => $mod->name]) !!}
</x-slot>

<x-slot:description>
    {!! __('The details for :mod on The Forge. :teaser', ['mod' => $mod->name, 'teaser' => $mod->teaser]) !!}
</x-slot>

<x-slot:header>
    <div class="flex w-full items-center justify-between gap-3">
        <h2 class="flex shrink-0 items-center gap-2 text-xl font-semibold leading-tight text-gray-200">
            <flux:icon.cube-transparent class="h-5 w-5" />
            {{ __('Mod Details') }}
        </h2>
        <div class="flex min-w-0 flex-wrap items-center justify-end gap-2">
            @unless ($this->hidesIgnoredContent)
                @unless ($mod->isCollaborator(auth()->user()))
                    <livewire:mod-subscribe-button
                        :mod-id="$mod->id"
                        wire:key="mod-subscribe-{{ $mod->id }}"
                    />
                @endunless
                @can('ignore', $mod)
                    <livewire:ignore-mod-button
                        :mod-id="$mod->id"
                        wire:key="mod-ignore-{{ $mod->id }}"
                    />
                @endcan
                <livewire:endorse-button
                    kind="mod"
                    :endorsable-id="$mod->id"
                    wire:key="mod-endorse-{{ $mod->id }}"
                />
                @auth
                    <livewire:mod-add-to-list
                        :source-id="$mod->id"
                        source-type="mod"
                        wire:key="mod-show-add-to-list-{{ $mod->id }}"
                    />
                    @if ($mod->addons_enabled)
                        @php
                            $createAddon = Illuminate\Support\Facades\Gate::inspect('create', [
                                App\Models\Addon::class,
                                $mod,
                            ]);
                        @endphp
                        @if ($createAddon->allowed())
                            <flux:button
                                href="{{ route('addon.guidelines', ['mod' => $mod->id]) }}"
                                size="sm"
                                data-test="create-addon"
                            >{{ __('Create Addon') }}</flux:button>
                        @else
                            <flux:tooltip :content="$createAddon->message()">
                                <div>
                                    <flux:button
                                        disabled="true"
                                        size="sm"
                                    >{{ __('Create Addon') }}</flux:button>
                                </div>
                            </flux:tooltip>
                        @endif
                    @endif
                @endauth
                @if ($mod->collaboratorCan(auth()->user(), App\Enums\CollaboratorPermission::ManageVersions))
                    @can('create', [App\Models\ModVersion::class, $mod])
                        <flux:button
                            href="{{ route('mod.version.create', ['mod' => $mod->id]) }}"
                            size="sm"
                        >
                            {{ __('Create Mod Version') }}
                        </flux:button>
                    @else
                        <flux:tooltip content="Must enable MFA to create mod versions.">
                            <div>
                                <flux:button
                                    disabled="true"
                                    size="sm"
                                >{{ __('Create Mod Version') }}</flux:button>
                            </div>
                        </flux:tooltip>
                    @endcan
                @endif
            @endunless
        </div>
    </div>
</x-slot>

@if ($openGraphImage)
    <x-slot:openGraphImage>{{ $openGraphImage }}</x-slot>
@endif

<div>
    @if ($this->hidesIgnoredContent)
        <x-ignored-content-notice :reason="$this->ignoreReason" />
    @else
        @if ($shouldShowWarnings && !empty($warningMessages))
            <div class="max-w-page mx-auto gap-6 px-4 pt-6 sm:px-6 sm:pb-6 sm:pt-0 lg:px-8">
                <flux:callout
                    icon="exclamation-triangle"
                    color="orange"
                    inline="inline"
                >
                    {{-- Buttons stay in the default slot: Blaze hoists a named slot out of any @if around it. --}}
                    <div class="@md:flex-row @md:items-center @md:justify-between flex flex-col gap-3">
                        <div class="flex flex-col gap-2">
                            <flux:callout.heading>Visibility Warning</flux:callout.heading>
                            <flux:callout.text>
                                @foreach ($warningMessages as $warning)
                                    <div>{{ $warning }}</div>
                                @endforeach
                            </flux:callout.text>
                        </div>
                        @if ($canRecheckLicense || $canCreateVersion)
                            <div class="flex shrink-0 flex-wrap items-center gap-2">
                                @if ($canRecheckLicense)
                                    <flux:button
                                        wire:click="verifyLicenseAndRepublish"
                                        data-test="verify-license-button"
                                    >{{ __('Verify license & republish') }}</flux:button>
                                @endif
                                @if ($canCreateVersion)
                                    <flux:button href="{{ route('mod.version.create', ['mod' => $mod->id]) }}">
                                        {{ __('Create Version') }}</flux:button>
                                @endif
                            </div>
                        @endif
                    </div>
                </flux:callout>
            </div>
        @endif

        <div class="max-w-page mx-auto grid grid-cols-1 gap-4 px-4 py-6 sm:px-6 sm:pt-0 lg:grid-cols-3 lg:px-8">
            <div class="flex flex-col gap-4 lg:col-span-2">

                {{-- Main Mod Details Card --}}
                <div
                    class="relative rounded-xl bg-gray-950 p-4 text-center shadow-md shadow-gray-950 drop-shadow-2xl filter-none sm:p-6 sm:text-left">
                    @if (auth()->user()?->isModOrAdmin() || CachedGate::allows('viewActions', $mod))
                        <livewire:mod.action
                            wire:key="mod-action-show-{{ $mod->id }}"
                            :mod-id="$mod->id"
                            :mod-name="$mod->name"
                            :mod-featured="(bool) $mod->featured"
                            :mod-disabled="(bool) $mod->disabled"
                            :mod-published="(bool) $mod->published_at && $mod->published_at <= now()"
                        />
                    @endif

                    <livewire:ribbon.mod
                        wire:key="mod-ribbon-show-{{ $mod->id }}"
                        :mod-id="$mod->id"
                        :disabled="$mod->disabled"
                        :published-at="$mod->published_at?->toISOString()"
                        :featured="$mod->featured"
                        :publicly-visible="$mod->publiclyVisibleWithoutQuery()"
                        :can-see-warnings="auth()->user()?->isModOrAdmin() || $mod->isCollaborator(auth()->user())"
                    />

                    <div class="flex flex-col gap-4 sm:flex-row sm:gap-6">
                        <div class="flex shrink-0 grow-0 items-center justify-center">
                            @if ($mod->thumbnail)
                                <img
                                    src="{{ $mod->thumbnailUrl }}"
                                    alt="{{ $mod->name }}"
                                    class="w-36 rounded-lg"
                                >
                            @else
                                <div class="flex h-36 w-36 items-center justify-center rounded-lg bg-gray-800">
                                    <flux:icon.cube-transparent class="h-20 w-20 text-gray-600" />
                                </div>
                            @endif
                        </div>
                        <div class="flex grow flex-col items-center justify-center text-gray-200 sm:items-start">
                            <div class="flex items-center justify-between space-x-3">
                                <h2 @class([
                                    'pb-1 sm:pb-2 text-3xl font-bold text-white',
                                    'sm:pr-12' =>
                                        auth()->user()?->isModOrAdmin() ||
                                        CachedGate::allows('viewActions', $mod),
                                ])>
                                    {{ $mod->name }}
                                    @if ($displayVersion)
                                        <span class="text-nowrap font-light text-gray-400">
                                            {{ $displayVersion->version }}
                                        </span>
                                    @endif
                                </h2>
                            </div>
                            @if ($mod->owner)
                                <p>
                                    {{ __('Created by') }}
                                    <a
                                        href="{{ $mod->owner->profile_url }}"
                                        class="hover:text-white"
                                    ><x-user-name
                                            :user="$mod->owner"
                                            class="underline"
                                        /></a>
                                </p>
                            @else
                                <p class="text-gray-400">{{ __('Unclaimed mod') }}</p>
                            @endif
                            <p title="{{ __('Exactly') }} {{ $mod->downloads }}">
                                {{ Number::downloads($mod->downloads) }}
                                {{ __(Str::plural('Download', $mod->downloads)) }}</p>
                            <p title="{{ __('Exactly') }} {{ $mod->endorsements_count }}">
                                {{ Number::format($mod->endorsements_count) }}
                                {{ __(Str::plural('Endorsement', $mod->endorsements_count)) }}</p>

                            {{-- Must live inside <main>: the layout hoists the header slot out of the Livewire component
                             root, where wire:click binds to nothing. --}}
                            <div class="mt-3">
                                <x-reaction-bar
                                    reactable-type="mod"
                                    :reactable-id="$mod->id"
                                    :counts="$this->reactionSummary->countsFor($mod->id)"
                                    :mine="$this->reactionSummary->mineFor($mod->id)"
                                    :whitelist="$this->reactionWhitelist"
                                    :can-react="auth()->check() && Gate::allows('react', $mod)"
                                />
                            </div>
                            <p class="mt-2 flex flex-wrap items-center gap-2">
                                @forelse ($displayBuilds as $displayBuild)
                                    <span
                                        class="badge-version {{ $displayBuild->latestSptVersion?->color_class ?? 'gray' }} inline-flex items-center text-nowrap rounded-md px-2 py-1 text-xs font-medium"
                                    >
                                        {{ $displayBuild->isLegacy() ? __('Legacy SPT Version') : $displayBuild->label() . ' ' . __('Compatible') }}
                                    </span>
                                @empty
                                    <span
                                        class="badge-version inline-flex items-center text-nowrap rounded-md bg-gray-200 px-2 py-1 text-xs font-medium text-gray-700"
                                    >
                                        {{ __('Unknown SPT Version') }}
                                    </span>
                                @endforelse
                            </p>
                        </div>
                    </div>

                    {{-- Mod Teaser --}}
                    @if ($mod->teaser)
                        <p class="mt-6 border-t-2 border-gray-800 pt-3 text-gray-200">
                            {{ $mod->teaser }}</p>
                    @endif
                </div>

                {{-- Mobile Download Button --}}
                @if ($displayVersion && $displayBuilds->isNotEmpty())
                    <div class="flex flex-col gap-2 lg:hidden">
                        @if ($displayBuilds->count() > 1)
                            <x-mod.build-download-menu
                                name="download-show-mobile"
                                :version="$displayVersion"
                                :builds="$displayBuilds"
                                :version-description-html="$displayVersion->description_html"
                                :version-updated-at="$displayVersion->updated_at"
                                :dependencies="$displayVersion->latestDependenciesResolved"
                            />
                        @else
                            @php
                                $displayBuild = $displayBuilds->first();
                            @endphp
                            <x-mod.download-button
                                name="download-show-mobile"
                                :mod-id="$mod->id"
                                :latest-version-id="$displayVersion->id"
                                :download-url="$displayBuild->downloadUrl()"
                                :version-string="$displayVersion->version"
                                :spt-version-formatted="$displayBuild->latestSptVersion?->version_formatted ??
                                    ($displayBuild->isLegacy() ? __('Legacy') : null)"
                                :spt-version-color-class="$displayBuild->latestSptVersion?->color_class ??
                                    ($displayBuild->isLegacy() ? 'gray' : null)"
                                :version-description-html="$displayVersion->description_html"
                                :version-updated-at="$displayVersion->updated_at"
                                :file-size="$displayBuild->formatted_file_size"
                                :dependencies="$displayVersion->latestDependenciesResolved"
                            />
                        @endif
                        <x-mod.last-download
                            :download="$lastDownload"
                            :update-available="$updateAvailable"
                            :latest-version="$displayVersion"
                        />
                    </div>
                @endif

                {{-- Mobile Cheat Notice Warning --}}
                @if ($requiresCheatNotice)
                    <div class="rounded-xl bg-red-700 p-3 shadow-md shadow-gray-950 drop-shadow-2xl sm:p-4 lg:hidden">
                        <div class="flex items-start gap-3">
                            <div class="flex-shrink-0 pt-0.5">
                                <flux:icon.exclamation-triangle
                                    variant="mini"
                                    class="size-5 text-white"
                                />
                            </div>
                            <div class="text-sm font-medium text-white">
                                <strong>Warning:</strong> This mod provides functionality similar to traditional
                                multiplayer
                                cheats but was designed exclusively for use with SPT. Attempting to use this software on
                                live EFT servers will not work and will result in an immediate and permanent ban from
                                EFT
                                and SPT. See our <a
                                    href="{{ route('static.content-guidelines') }}#anti-cheat-policy"
                                    target="_blank"
                                    class="text-white underline hover:text-red-200"
                                >Content Guidelines</a> for more information.
                            </div>
                        </div>
                    </div>
                @endif

                {{-- Tabs --}}
                <div
                    x-data="{ selectedTab: window.location.hash ? (window.location.hash.includes('-comment-') ? window.location.hash.substring(1).split('-comment-')[0] : window.location.hash.substring(1)) : 'description' }"
                    x-init="$watch('selectedTab', (tab) => { window.location.hash = tab });
                    if (selectedTab === 'comments' && window.location.hash.includes('-comment-')) {
                        $nextTick(() => {
                            const lazyEl = $refs.commentsTab?.querySelector('[x-intersect]');
                            const expr = lazyEl?.getAttribute('x-intersect');
                            if (lazyEl && expr) window.Alpine.evaluate(lazyEl, expr);
                        });
                    }"
                    class="flex flex-col gap-4 lg:col-span-2"
                >
                    <div>
                        {{-- Mobile Dropdown --}}
                        <div class="sm:hidden">
                            <flux:select
                                variant="listbox"
                                x-model="selectedTab"
                                label:sr-only="{{ __('Select a tab') }}"
                            >
                                <flux:select.option value="description">{{ __('Description') }}</flux:select.option>
                                <flux:select.option value="versions">{{ $versionCount }}
                                    {{ __(Str::plural('Version', $versionCount)) }}</flux:select.option>
                                @if ($mod->addons_enabled)
                                    <flux:select.option value="addons">{{ $addonCount }}
                                        {{ __(Str::plural('Addon', $addonCount)) }}</flux:select.option>
                                @endif
                                @if ($dependentCount > 0)
                                    <flux:select.option value="dependents">{{ $dependentCount }}
                                        {{ __(Str::plural('Dependent', $dependentCount)) }}</flux:select.option>
                                @endif
                                @if (!$mod->comments_disabled || auth()->user()?->isModOrAdmin() || $mod->isCollaborator(auth()->user()))
                                    <flux:select.option value="comments">{{ $commentCount }}
                                        {{ __(Str::plural('Comment', $commentCount)) }}</flux:select.option>
                                @endif
                                @if ($showIssuesTab)
                                    <flux:select.option value="issues">{{ $issueCount }}
                                        {{ __(Str::plural('Issue', $issueCount)) }}</flux:select.option>
                                @endif
                            </flux:select>
                        </div>

                        {{-- Desktop Tabs --}}
                        <div class="hidden sm:block">
                            <nav
                                class="flex gap-1 rounded-xl bg-gray-950 p-1 shadow-md shadow-gray-950"
                                aria-label="Tabs"
                            >
                                <x-tab-button name="Description" />
                                <x-tab-button
                                    name="Versions"
                                    value="versions"
                                    :count="$versionCount"
                                />
                                @if ($mod->addons_enabled)
                                    <x-tab-button
                                        name="Addons"
                                        value="addons"
                                        :count="$addonCount"
                                    />
                                @endif
                                @if ($dependentCount > 0)
                                    <x-tab-button
                                        name="Dependents"
                                        value="dependents"
                                        :count="$dependentCount"
                                    />
                                @endif
                                @if (!$mod->comments_disabled || auth()->user()?->isModOrAdmin() || $mod->isCollaborator(auth()->user()))
                                    <x-tab-button
                                        name="Comments"
                                        value="comments"
                                        :count="$commentCount"
                                    />
                                @endif
                                @if ($showIssuesTab)
                                    <x-tab-button
                                        name="Issues"
                                        value="issues"
                                        :count="$issueCount"
                                        data-test="issues-tab"
                                    />
                                @endif
                            </nav>
                        </div>
                    </div>

                    {{-- Mod Description --}}
                    <div x-show="selectedTab === 'description'">
                        <livewire:mod.show.description-tab
                            wire:key="description-tab-{{ $mod->id }}"
                            :mod-id="$mod->id"
                        />
                    </div>

                    {{-- Mod Versions --}}
                    <div x-show="selectedTab === 'versions'">
                        <livewire:mod.show.versions-tab
                            wire:key="versions-tab-{{ $mod->id }}"
                            :mod-id="$mod->id"
                        />
                    </div>

                    {{-- Addons --}}
                    @if ($mod->addons_enabled)
                        <div
                            x-show="selectedTab === 'addons'"
                            x-cloak
                        >
                            <livewire:mod.show.addons-tab
                                wire:key="addons-tab-{{ $mod->id }}"
                                :mod-id="$mod->id"
                            />
                        </div>
                    @endif

                    {{-- Dependents --}}
                    @if ($dependentCount > 0)
                        <div
                            x-show="selectedTab === 'dependents'"
                            x-cloak
                        >
                            <livewire:mod.show.dependents-tab
                                wire:key="dependents-tab-{{ $mod->id }}"
                                :mod-id="$mod->id"
                            />
                        </div>
                    @endif

                    {{-- Comments --}}
                    @if (!$mod->comments_disabled || auth()->user()?->isModOrAdmin() || $mod->isCollaborator(auth()->user()))
                        <div
                            x-ref="commentsTab"
                            x-show="selectedTab === 'comments'"
                        >
                            <livewire:mod.show.comments-tab
                                wire:key="comments-tab-{{ $mod->id }}"
                                :mod-id="$mod->id"
                            />
                        </div>
                    @endif

                    {{-- Issues --}}
                    @if ($showIssuesTab)
                        <div
                            x-show="selectedTab === 'issues'"
                            x-cloak
                        >
                            <livewire:mod.show.issues-tab
                                wire:key="issues-tab-{{ $mod->id }}"
                                :mod-id="$mod->id"
                            />
                        </div>
                    @endif
                </div>
            </div>

            {{-- Right Column --}}
            <div class="col-span-1 flex flex-col gap-4">

                {{-- Desktop Download Button --}}
                @if ($displayVersion && $displayBuilds->isNotEmpty())
                    <div class="hidden flex-col gap-2 lg:flex">
                        @if ($displayBuilds->count() > 1)
                            <x-mod.build-download-menu
                                name="download-show-desktop"
                                :version="$displayVersion"
                                :builds="$displayBuilds"
                                :version-description-html="$displayVersion->description_html"
                                :version-updated-at="$displayVersion->updated_at"
                                :dependencies="$displayVersion->latestDependenciesResolved"
                            />
                        @else
                            @php
                                $displayBuild = $displayBuilds->first();
                            @endphp
                            <x-mod.download-button
                                name="download-show-desktop"
                                :mod-id="$mod->id"
                                :latest-version-id="$displayVersion->id"
                                :download-url="$displayBuild->downloadUrl()"
                                :version-string="$displayVersion->version"
                                :spt-version-formatted="$displayBuild->latestSptVersion?->version_formatted ??
                                    ($displayBuild->isLegacy() ? __('Legacy') : null)"
                                :spt-version-color-class="$displayBuild->latestSptVersion?->color_class ??
                                    ($displayBuild->isLegacy() ? 'gray' : null)"
                                :version-description-html="$displayVersion->description_html"
                                :version-updated-at="$displayVersion->updated_at"
                                :file-size="$displayBuild->formatted_file_size"
                                :dependencies="$displayVersion->latestDependenciesResolved"
                            />
                        @endif
                        <x-mod.last-download
                            :download="$lastDownload"
                            :update-available="$updateAvailable"
                            :latest-version="$displayVersion"
                        />
                    </div>
                @endif

                {{-- Required Dependencies --}}
                @if ($displayVersion?->latestDependenciesResolved->isNotEmpty())
                    <div class="rounded-xl bg-gray-950 p-4 shadow-md shadow-gray-950 drop-shadow-2xl sm:p-6">
                        <h2 class="text-2xl font-bold text-gray-100">
                            {{ $displayVersion->latestDependenciesResolved->count() === 1 ? __('Required Dependency') : __('Required Dependencies') }}
                        </h2>
                        <p class="mb-4 mt-2 text-sm text-gray-400">
                            {{ $displayVersion->latestDependenciesResolved->count() === 1
                                ? __('The latest version of this mod requires the following mod to be installed as well.')
                                : __('The latest version of this mod requires the following mods to be installed as well.') }}
                        </p>
                        <ul
                            role="list"
                            class="divide-y divide-gray-800"
                        >
                            @foreach ($displayVersion->latestDependenciesResolved as $dependency)
                                @continue($dependency->mod === null)
                                <li class="py-3 first:pt-0 last:pb-0">
                                    <a
                                        href="{{ route('mod.show', [$dependency->mod->id, $dependency->mod->slug]) }}"
                                        wire:navigate
                                        class="group flex items-center gap-3"
                                    >
                                        {{-- Mod Thumbnail --}}
                                        @if ($dependency->mod->thumbnail)
                                            <img
                                                src="{{ $dependency->mod->thumbnailUrl }}"
                                                @if ($dependency->mod->thumbnailSrcset) srcset="{{ $dependency->mod->thumbnailSrcset }}"
                                                sizes="3rem" @endif
                                                alt="{{ $dependency->mod->name }}"
                                                width="192"
                                                height="192"
                                                loading="lazy"
                                                decoding="async"
                                                class="h-12 w-12 flex-shrink-0 rounded-lg object-cover"
                                            >
                                        @else
                                            <div
                                                class="flex h-12 w-12 flex-shrink-0 items-center justify-center rounded-lg bg-gray-800">
                                                <flux:icon.cube-transparent class="h-6 w-6 text-gray-600" />
                                            </div>
                                        @endif

                                        {{-- Mod Info --}}
                                        <div class="min-w-0 flex-1">
                                            <p
                                                class="flex min-w-0 items-center gap-2 text-sm font-semibold text-gray-100 group-hover:text-cyan-400">
                                                <span class="truncate">{{ $dependency->mod->name }}</span>
                                                <span class="shrink-0"><x-ignored-badge :mod="$dependency->mod" /></span>
                                            </p>
                                            <p class="text-xs text-gray-400">
                                                {{ __('Requires') }} v{{ $dependency->version }}
                                                @if ($dependency->mod->owner)
                                                    by
                                                    <x-user-name :user="$dependency->mod->owner" />
                                                @endif
                                            </p>
                                        </div>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                {{-- Profile Binding Notice --}}
                @if ($requiresProfileBindingNotice)
                    <div class="rounded-xl bg-amber-600 p-3 shadow-md shadow-gray-950 drop-shadow-2xl sm:p-4">
                        <div class="flex items-center gap-3">
                            <div class="flex-shrink-0">
                                <flux:icon.exclamation-triangle
                                    variant="mini"
                                    class="size-5 text-white"
                                />
                            </div>
                            <div class="text-sm font-medium text-white">
                                <strong>Notice:</strong> This mod <em>may</em> make permanent changes to your profile,
                                and
                                <em>may</em> not be removable without starting a new profile. <a
                                    href="https://wiki.sp-tushonka.com/SPT_4x/Profiles#mods"
                                    target="_blank"
                                    class="text-white underline hover:text-white"
                                >More information.</a>
                            </div>
                        </div>
                    </div>
                @endif

                {{-- Desktop Cheat Notice Warning --}}
                @if ($requiresCheatNotice)
                    <div
                        class="hidden rounded-xl bg-red-700 p-3 shadow-md shadow-gray-950 drop-shadow-2xl sm:p-4 lg:block">
                        <div class="flex items-start gap-3">
                            <div class="flex-shrink-0 pt-0.5">
                                <flux:icon.exclamation-triangle
                                    variant="mini"
                                    class="size-5 text-white"
                                />
                            </div>
                            <div class="text-sm font-medium text-white">
                                <strong>Warning:</strong> This mod provides functionality similar to traditional
                                multiplayer
                                cheats but was designed exclusively for use with SPT. Attempting to use this software on
                                live EFT servers will not work and will result in an immediate and permanent ban from
                                EFT
                                and SPT. See our <a
                                    href="{{ route('static.content-guidelines') }}#anti-cheat-policy"
                                    target="_blank"
                                    class="text-white underline hover:text-red-200"
                                >Content Guidelines</a> for more information.
                            </div>
                        </div>
                    </div>
                @endif

                @if (config('discord-panel.enabled') && $this->hasDiscordThread)
                    <livewire:mod.discord-thread-panel
                        wire:key="discord-thread-panel-{{ $mod->id }}"
                        :mod-id="$mod->id"
                    />
                @endif

                @unless ($mod->owner)
                    <div class="rounded-xl bg-gray-950 p-4 shadow-md shadow-gray-950 drop-shadow-2xl sm:p-6">
                        <h2 class="text-2xl font-bold text-gray-100">{{ __('Unclaimed') }}</h2>
                        <p class="mt-2 text-sm text-gray-400">
                            {{ __('This mod was imported without an owner. If the source repository is yours, you can claim it.') }}
                        </p>
                        <div class="mt-4">
                            <livewire:mod-claim :mod-id="$mod->id" />
                        </div>
                    </div>
                @endunless

                {{-- Additional Mod Details --}}
                <div
                    class="rounded-xl bg-gray-950 p-4 shadow-md shadow-gray-950 drop-shadow-2xl sm:p-6"
                    data-test="details-panel"
                >
                    <h2 class="text-2xl font-bold text-gray-100">{{ __('Details') }}</h2>
                    <ul
                        role="list"
                        class="divide-y divide-gray-800 text-gray-100"
                    >
                        <li class="px-4 py-4 last:pb-0 sm:px-0">
                            <h3 class="font-bold">{{ __('GUID') }}</h3>
                            <p class="flex items-center gap-2">
                                @if ($mod->guid)
                                    <span
                                        class="truncate font-mono text-sm"
                                        title="{{ $mod->guid }}"
                                    >{{ $mod->guid }}</span>
                                    <button
                                        x-data="{ copied: false }"
                                        @click="navigator.clipboard.writeText('{{ $mod->guid }}'); copied = true; setTimeout(() => copied = false, 2000)"
                                        class="inline-flex h-4 w-4 flex-shrink-0 items-center justify-center text-gray-400 hover:text-gray-200"
                                        title="Copy GUID"
                                    >
                                        <flux:icon.clipboard-document
                                            x-show="!copied"
                                            class="size-4"
                                        />
                                        <flux:icon.check
                                            x-show="copied"
                                            x-cloak
                                            class="size-4"
                                        />
                                    </button>
                                @else
                                    <span class="italic text-gray-400">{{ __('Not Available') }}</span>
                                @endif
                            </p>
                        </li>
                        @php
                            [$maintainers, $collaborators] = $mod->maintainersAndCollaborators();
                        @endphp
                        <x-collaborator-list
                            :heading="__('Maintainers')"
                            :users="$maintainers"
                            test="maintainers"
                        />
                        <x-collaborator-list
                            :heading="__('Collaborators')"
                            :users="$collaborators"
                            test="collaborators"
                        />
                        @if ($mod->category)
                            <li class="px-4 py-4 last:pb-0 sm:px-0">
                                <h3 class="font-bold">{{ __('Category') }}</h3>
                                <p class="truncate">
                                    <a
                                        href="{{ route('mods', ['category' => $mod->category->slug]) }}"
                                        class="text-gray-200 underline hover:text-white"
                                    >
                                        {{ $mod->category->title }}
                                    </a>
                                </p>
                            </li>
                        @endif
                        @if ($mod->license)
                            <x-license-detail
                                :license="$mod->license"
                                :source-code-links="$mod->sourceCodeLinks"
                            />
                        @endif
                        @if ($mod->sourceCodeLinks->isNotEmpty())
                            <li class="px-4 py-4 last:pb-0 sm:px-0">
                                <h3 class="font-bold">{{ __('Source Code') }}</h3>
                                @foreach ($mod->sourceCodeLinks as $link)
                                    <p class="truncate">
                                        @if ($link->label !== '')
                                            <span class="text-gray-200">{{ $link->label }}:</span>
                                            <a
                                                href="{{ $link->url }}"
                                                title="{{ $link->url }}"
                                                target="_blank"
                                                class="text-gray-200 underline hover:text-white"
                                            >
                                                {{ $link->url }}
                                            </a>
                                        @else
                                            <a
                                                href="{{ $link->url }}"
                                                title="{{ $link->url }}"
                                                target="_blank"
                                                class="text-gray-200 underline hover:text-white"
                                            >
                                                {{ $link->url }}
                                            </a>
                                        @endif
                                    </p>
                                @endforeach
                            </li>
                        @endif
                        @php
                            $virusTotalBuilds = $displayBuilds->filter(
                                fn($build) => $build->virusTotalLinks->isNotEmpty(),
                            );
                        @endphp
                        @if ($virusTotalBuilds->isNotEmpty())
                            <li class="px-4 py-4 last:pb-0 sm:px-0">
                                <h3 class="font-bold">{{ __('Latest Version VirusTotal Results') }}</h3>
                                @foreach ($virusTotalBuilds as $virusTotalBuild)
                                    @if ($displayBuilds->count() > 1)
                                        <p class="mt-2 text-xs font-semibold text-gray-400">
                                            {{ $virusTotalBuild->label() }}</p>
                                    @endif
                                    @foreach ($virusTotalBuild->virusTotalLinks as $virusTotalLink)
                                        <p class="truncate">
                                            @if ($virusTotalLink->label !== '')
                                                <span class="text-gray-200">{{ $virusTotalLink->label }}:</span>
                                            @endif
                                            <a
                                                href="{{ $virusTotalLink->url }}"
                                                title="{{ $virusTotalLink->url }}"
                                                target="_blank"
                                                class="text-gray-200 underline hover:text-white"
                                            >
                                                {{ $virusTotalLink->url }}
                                            </a>
                                        </p>
                                    @endforeach
                                @endforeach
                            </li>
                        @endif
                        <li class="flex flex-row items-center gap-2 px-4 py-4 last:pb-0 sm:px-0">
                            <flux:icon
                                icon="{{ $fikaStatus->icon() }}"
                                variant="micro"
                                class="{{ $fikaStatus->colorClass() }} size-4 grow-0"
                            />
                            <h3 class="grow text-gray-100">
                                {{ $fikaStatus->modLabel() }}
                            </h3>
                        </li>
                        @if ($mod->contains_ads)
                            <li class="flex flex-row items-center gap-2 px-4 py-4 last:pb-0 sm:px-0">
                                <flux:icon.check-circle
                                    variant="micro"
                                    class="size-4 grow-0 text-green-500"
                                />
                                <h3 class="grow text-gray-100">
                                    {{ __('Includes Advertising') }}
                                </h3>
                            </li>
                        @endif
                    </ul>
                </div>

                {{-- List & Favourite Presence --}}
                @if ($presenceSummary)
                    <div class="rounded-xl bg-gray-950 p-4 shadow-md shadow-gray-950 drop-shadow-2xl sm:p-6">
                        <p class="text-sm text-gray-400">
                            {{ $presenceSummary['sentence'] }}
                            <span class="italic text-gray-500">{{ $presenceSummary['flavour'] }}</span>
                        </p>
                    </div>
                @endif

                <livewire:report-component
                    variant="link"
                    :reportable-id="$mod->id"
                    :reportable-type="get_class($mod)"
                />
            </div>
        </div>

        @if (Gate::allows('manage', [App\Models\CommentBan::class, $mod]))
            <livewire:comments.ban-modal
                wire:key="comment-ban-modal-mod-{{ $mod->id }}"
                subject-type="mod"
                :subject-id="$mod->id"
            />
        @endif
    @endif
</div>
