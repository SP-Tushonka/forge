@php
    $report = $this->report;
    $sptLineColors = [
        'spt5' => ['text' => 'text-stats-spt-5', 'bg' => 'bg-stats-spt-5'],
        'spt4' => ['text' => 'text-stats-spt-4', 'bg' => 'bg-stats-spt-4'],
        'spt3' => ['text' => 'text-stats-spt-3', 'bg' => 'bg-stats-spt-3'],
        'legacy' => ['text' => 'text-stats-spt-legacy', 'bg' => 'bg-stats-spt-legacy'],
    ];
@endphp

<x-slot:title>
    {{ __(':mod stats - The Forge', ['mod' => $this->mod->name]) }}
</x-slot>

<x-slot:description>
    {{ __('Download, view and engagement stats for :mod.', ['mod' => $this->mod->name]) }}
</x-slot>

<x-slot:header>
    <h2 class="text-xl font-semibold leading-tight text-gray-100">
        {{ __('Stats') }} for
        <a
            href="{{ $this->mod->detail_url }}"
            class="hover:underline"
        >{{ $this->mod->name }}</a>
    </h2>
</x-slot>

<div class="max-w-page mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
    {{-- Not in the header slot: layout slots render outside the component root, where wire:model never binds. --}}
    <x-stats.controls
        :range="$this->range"
        class="justify-end"
    />

    <x-stats.summary :tiles="$report['summary']" />

    <x-stats.traffic-chart
        :points="$report['traffic']"
        :since="$report['since']"
        :range="$this->range"
        :heading="__('Downloads & views')"
    />

    <x-stats.stacked-bars
        :heading="__('Downloads per version')"
        :series="$report['versions']"
    />

    <x-stats.stacked-bars
        :heading="__('Downloads per SPT version')"
        :series="$report['spt_lines']"
        :colors="$sptLineColors"
        :note="__('A build counts toward the newest SPT major version it covers.')"
    />

    <div class="grid gap-4 lg:grid-cols-2">
        <x-stats.countries :countries="$report['countries']" />
        <x-stats.engagement :points="$report['engagement']" />
    </div>

    <section class="rounded-lg bg-gray-900 p-4 shadow-xl">
        <flux:heading class="mb-3">
            {{ trans_choice('{0} No mods depend on this one|{1} 1 mod depends on this one|[2,*] :count mods depend on this one', $report['downstream']['count'], ['count' => Number::format($report['downstream']['count'])]) }}
        </flux:heading>

        @if ($report['downstream']['top'] !== [])
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Mod') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Downloads in this period') }}</flux:table.column>
                </flux:table.columns>
                <flux:table.rows>
                    @foreach ($report['downstream']['top'] as $dependent)
                        <flux:table.row :key="$dependent['url']">
                            <flux:table.cell>
                                <flux:link :href="$dependent['url']">{{ $dependent['name'] }}</flux:link>
                            </flux:table.cell>
                            <flux:table.cell
                                align="end"
                                class="tabular-nums"
                            >{{ Number::format($dependent['downloads']) }}</flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>

            @if ($report['downstream']['count'] > count($report['downstream']['top']))
                <flux:text
                    size="sm"
                    class="mt-2"
                >
                    {{ __('+ :count more', ['count' => $report['downstream']['count'] - count($report['downstream']['top'])]) }}
                </flux:text>
            @endif
        @endif
    </section>

    @if ($report['issues'] !== null)
        <x-stats.issues :issues="$report['issues']" />
    @endif

    <x-stats.footer :since="$report['since']" />
</div>
