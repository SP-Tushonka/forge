@props(['version', 'builds', 'modalName', 'isDownloadable', 'verificationModalName', 'canManage'])

<div class="mt-4 overflow-x-auto">
    <table class="w-full min-w-[40rem] text-left text-sm">
        <thead class="text-gray-400">
            <tr>
                <th class="py-2 pr-4 font-medium">{{ __('SPT version') }}</th>
                <th class="py-2 pr-4 font-medium">{{ __('Size') }}</th>
                <th class="py-2 pr-4 font-medium">{{ __('Downloads') }}</th>
                <th class="py-2 pr-4 font-medium">{{ __('Verified') }}</th>
                <th class="py-2 pr-4 font-medium">{{ __('VirusTotal') }}</th>
                <th class="py-2"></th>
                @if ($canManage)
                    <th class="w-10 py-2"></th>
                @endif
            </tr>
        </thead>
        <tbody>
            @foreach ($builds as $build)
                <tr
                    wire:key="version-build-{{ $build->id }}"
                    @class(['border-t border-gray-800', 'opacity-60' => $build->disabled])
                >
                    <td class="py-2 pr-4">
                        <div class="flex flex-wrap items-center gap-2">
                            <span
                                class="badge-version {{ $build->latestSptVersion?->color_class ?? 'gray' }} inline-flex items-center text-nowrap rounded px-1.5 py-0.5 text-xs font-medium"
                            >
                                {{ $build->label() }}
                            </span>
                            @if ($build->rangeLabel() !== '')
                                <span class="text-xs text-gray-400">{{ $build->rangeLabel() }}</span>
                            @endif
                            @if ($build->disabled)
                                <span
                                    class="inline-flex items-center rounded bg-amber-900/40 px-1.5 py-0.5 text-xs font-medium text-amber-400"
                                >
                                    {{ __('Disabled') }}
                                </span>
                            @endif
                        </div>
                    </td>
                    <td class="whitespace-nowrap py-2 pr-4 text-gray-400">{{ $build->formatted_file_size ?? '—' }}</td>
                    <td class="py-2 pr-4 text-gray-300">
                        <flux:tooltip position="top">
                            <span class="cursor-help">{{ Number::downloads($build->downloads) }}</span>
                            <flux:tooltip.content>{{ __('Exactly') }} {{ $build->downloads }}</flux:tooltip.content>
                        </flux:tooltip>
                    </td>
                    <td class="py-2 pr-4">
                        <livewire:verification-status
                            wire:key="verification-status-build-{{ $build->id }}-{{ $build->updated_at?->timestamp }}"
                            :verifiable-id="$build->id"
                            :verifiable-type="\App\Models\ModVersionBuild::class"
                            :modal-name="$verificationModalName($build)"
                        />
                    </td>
                    <td class="py-2 pr-4">
                        @if ($build->virusTotalLinks->isNotEmpty())
                            <flux:tooltip
                                position="top"
                                align="start"
                                gap="0"
                            >
                                <span class="cursor-help text-gray-200 underline">{{ __('Results') }}</span>
                                <flux:tooltip.content class="max-w-xs text-left">
                                    <div class="text-xs">
                                        <div class="mb-1 text-left font-semibold">{{ __('VirusTotal Results:') }}</div>
                                        <div class="space-y-1.5">
                                            @foreach ($build->virusTotalLinks as $virusTotalLink)
                                                <p class="truncate">
                                                    @if ($virusTotalLink->label !== '')
                                                        <span
                                                            class="text-gray-200">{{ $virusTotalLink->label }}:</span>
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
                                        </div>
                                    </div>
                                </flux:tooltip.content>
                            </flux:tooltip>
                        @else
                            <span class="text-gray-600">—</span>
                        @endif
                    </td>
                    <td class="py-2 text-right">
                        @if ($isDownloadable($build))
                            <flux:modal.trigger name="{{ $modalName($build) }}">
                                <flux:button
                                    size="sm"
                                    icon="arrow-down-tray"
                                >{{ __('Download') }}</flux:button>
                            </flux:modal.trigger>
                        @else
                            <span class="block text-center text-xs text-gray-500">{{ __('hidden') }}</span>
                        @endif
                    </td>
                    @if ($canManage)
                        <td class="py-2 pl-2 text-right">
                            <livewire:mod.build-action
                                wire:key="build-action-{{ $build->id }}-{{ $builds->count() }}-{{ $build->updated_at?->timestamp }}"
                                :build-id="$build->id"
                                :version-id="$version->id"
                                :mod-id="$version->mod_id"
                                :build-label="$build->label()"
                                :version-number="$version->version"
                                :build-disabled="$build->disabled"
                            />
                        </td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

@cachedCan('create', [App\Models\ModVersionBuild::class, $version])
    <div class="mt-3">
        <flux:button
            size="sm"
            icon="plus"
            x-on:click="$dispatch('open-build-form', { versionId: {{ $version->id }} })"
        >{{ __('Add Build') }}</flux:button>
    </div>
@endcachedCan
