<div
    id="{{ $name }}-menu"
    class="{{ $name === 'download-show-mobile' ? 'lg:hidden block' : 'hidden lg:block' }}"
    x-data="{
        last: null,
        init() {
            this.last = localStorage.getItem('forge.lastSptVersion')
        },
        newest(row) {
            return JSON.parse(row.dataset.sptVersions)[0] ?? null
        },
        covers(row) {
            return this.last !== null && JSON.parse(row.dataset.sptVersions).includes(this.last)
        },
        pick(row, modal) {
            const newest = this.newest(row)
    
            if (newest !== null) {
                localStorage.setItem('forge.lastSptVersion', newest)
            }
    
            $flux.modal(modal).show()
        },
    }"
>
    <flux:dropdown
        class="w-full"
        position="bottom"
        align="start"
    >
        <button
            type="button"
            class="flex h-20 w-full items-center justify-center gap-3 rounded-xl bg-cyan-700 px-4 text-lg font-extrabold text-white shadow-md shadow-gray-950 drop-shadow-2xl hover:bg-cyan-600"
        >
            <div class="flex flex-col items-center justify-center">
                <div>{{ __('Download Latest Version') }} ({{ $version->version }})</div>
                <div class="text-sm font-normal opacity-75">
                    {{ __('Choose from :count builds', ['count' => $builds->count()]) }}
                </div>
            </div>
            <flux:icon
                name="chevron-down"
                class="size-5 shrink-0"
            />
        </button>

        <flux:menu class="w-96 max-w-[calc(100vw-2rem)]">
            <div class="px-2 py-1 text-xs font-medium text-gray-400">{{ __('Choose your SPT version') }}</div>
            @foreach ($builds as $build)
                <flux:menu.item
                    id="{{ $modalName($build) }}-row"
                    data-spt-versions="{{ json_encode($sptVersions($build)) }}"
                    x-on:click="pick($el, '{{ $modalName($build) }}')"
                >
                    <div class="flex w-full items-center justify-between gap-4">
                        <span class="flex items-center gap-2">
                            <span
                                class="badge-version {{ $build->latestSptVersion?->color_class ?? 'gray' }} inline-flex items-center text-nowrap rounded px-1.5 py-0.5 text-xs font-medium"
                            >
                                {{ $build->label() }}
                            </span>
                            <span
                                x-show="covers($el.closest('[data-spt-versions]'))"
                                x-cloak
                                class="rounded bg-cyan-900/50 px-1.5 py-0.5 text-xs font-medium text-cyan-300"
                            >
                                {{ __('last used') }}
                            </span>
                        </span>
                        <span class="text-right text-xs text-gray-400">
                            @if ($build->rangeLabel() !== '')
                                <span class="block">{{ $build->rangeLabel() }}</span>
                            @endif
                            @if ($build->formatted_file_size)
                                <span class="block">{{ $build->formatted_file_size }}</span>
                            @endif
                        </span>
                    </div>
                </flux:menu.item>
            @endforeach
        </flux:menu>
    </flux:dropdown>

    @foreach ($builds as $build)
        <x-mod.version-download-modal
            :name="$modalName($build)"
            :download-url="$build->downloadUrl()"
            :version-string="$version->version"
            :spt-version-formatted="$build->latestSptVersion?->version_formatted ?? ($build->isLegacy() ? __('Legacy') : null)"
            :spt-version-color-class="$build->latestSptVersion?->color_class ?? ($build->isLegacy() ? 'gray' : null)"
            :version-description-html="$versionDescriptionHtml"
            :version-updated-at="$versionUpdatedAt"
            :file-size="$build->formatted_file_size"
            :dependencies="$dependencies"
        />
    @endforeach
</div>
