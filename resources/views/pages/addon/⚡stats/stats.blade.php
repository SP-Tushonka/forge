@php
    $report = $this->report;
@endphp

<x-slot:title>
    {{ __(':addon stats - The Forge', ['addon' => $this->addon->name]) }}
</x-slot>

<x-slot:description>
    {{ __('Download, view and engagement stats for :addon.', ['addon' => $this->addon->name]) }}
</x-slot>

<x-slot:header>
    <h2 class="text-xl font-semibold leading-tight text-gray-100">
        {{ __('Stats') }} for
        <a
            href="{{ $this->addon->detail_url }}"
            class="hover:underline"
        >{{ $this->addon->name }}</a>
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

    <div class="grid gap-4 lg:grid-cols-2">
        <x-stats.countries :countries="$report['countries']" />
        <x-stats.engagement :points="$report['engagement']" />
    </div>

    <x-stats.footer :since="$report['since']" />
</div>
