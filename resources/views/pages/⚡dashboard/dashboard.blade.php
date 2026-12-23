<x-slot:title>
    {{ __('Your Dashboard - The Forge') }}
</x-slot>

<x-slot:description>
    {{ __('The dashboard for your account on the Forge.') }}
</x-slot>

<x-slot:header>
    <h2 class="text-xl font-semibold leading-tight text-gray-100">
        {{ __('Dashboard') }}
    </h2>
</x-slot>

<div>
    <livewire:timezone-warning />

    <div class="max-w-page mx-auto space-y-4 px-4 pt-6 sm:px-6 sm:pt-0 lg:px-8">
        @session('status')
            <flux:callout
                icon="check-circle"
                color="green"
            >
                <flux:callout.text>{{ $value }}</flux:callout.text>
            </flux:callout>
        @endsession

        @foreach ($this->blockedKinds as $kind)
            <flux:callout
                wire:key="blocked-{{ $kind->value }}"
                icon="no-symbol"
                color="red"
            >
                <flux:callout.text>{{ $kind->blockedMemberMessage() }}</flux:callout.text>
            </flux:callout>
        @endforeach

        @if ($this->subject === null)
            @unless (in_array(App\Enums\PublishingBlockKind::Mod, $this->blockedKinds, true))
                @php
                    $createMod = Illuminate\Support\Facades\Gate::inspect('create', App\Models\Mod::class);
                @endphp

                <div class="rounded-lg bg-gray-900 p-8 text-center shadow-xl">
                    <flux:heading size="lg">{{ __('You have no mods yet') }}</flux:heading>
                    <flux:text class="mt-2">{{ __('Stats for your mods will appear here once you upload one.') }}
                    </flux:text>
                    @if ($createMod->allowed())
                        <flux:button
                            href="{{ route('mod.create') }}"
                            variant="primary"
                            class="mt-4"
                        >{{ __('Create a mod') }}</flux:button>
                    @else
                        <flux:tooltip :content="$createMod->message()">
                            <div class="mt-4 inline-block">
                                <flux:button
                                    disabled="true"
                                    variant="primary"
                                >{{ __('Create a mod') }}</flux:button>
                            </div>
                        </flux:tooltip>
                    @endif
                </div>
            @endunless
        @else
            @php
                $showsAddons = $this->subject === App\Enums\StatsSubject::Addon;
            @endphp

            {{-- Not in the header slot: layout slots render outside the component root, where wire:model never binds. --}}
            <div class="flex flex-wrap items-center justify-between gap-3">
                @if (count($this->subjects) > 1)
                    <flux:radio.group
                        wire:model.live="tab"
                        variant="segmented"
                        size="sm"
                        :aria-label="__('Show stats for')"
                    >
                        <flux:radio
                            value="mods"
                            :label="__('Mods')"
                        />
                        <flux:radio
                            value="addons"
                            :label="__('Addons')"
                        />
                    </flux:radio.group>
                @endif

                <x-stats.controls
                    :range="$this->range"
                    class="ms-auto justify-end"
                />
            </div>

            <x-stats.summary :tiles="$this->report['summary']" />

            <x-stats.traffic-chart
                :points="$this->report['traffic']"
                :since="$this->report['since']"
                :range="$this->range"
                :heading="$showsAddons
                    ? __('Downloads & views, all your addons')
                    : __('Downloads & views, all your mods')"
            />

            <x-stats.overview-table
                :rows="$this->rows"
                :heading="$showsAddons
                    ? trans_choice('{1} Your addon|[2,*] Your :count addons', count($this->rows), [
                        'count' => count($this->rows),
                    ])
                    : trans_choice('{1} Your mod|[2,*] Your :count mods', count($this->rows), [
                        'count' => count($this->rows),
                    ])"
                :name-label="$showsAddons ? __('Addon') : __('Mod')"
                :sort-by="$sortBy"
                :sort-direction="$sortDirection"
                :show-parent="$showsAddons"
            />

            <flux:text
                size="sm"
                class="pb-6 text-center"
            >{{ $showsAddons ? __('All times are UTC. Each addon links to its full stats page.') : __('All times are UTC. Each mod links to its full stats page.') }}
            </flux:text>
        @endif
    </div>
</div>
