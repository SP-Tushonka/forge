<div>
    <x-slot name="header">
        <div class="flex w-full items-center justify-between">
            <div>
                <h2 class="text-xl font-semibold leading-tight text-gray-200">
                    {{ __('Moderation Actions') }}
                </h2>
            </div>
        </div>
    </x-slot>

    <div class="max-w-page mx-auto px-6 lg:px-8">
        @if ($this->getActiveFilters())
            <div class="mb-4 mt-6 sm:mt-0">
                <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:gap-3">
                    <span class="flex-shrink-0 text-sm font-medium text-gray-300">Filtering:</span>
                    <div class="min-w-0">
                        <flux:breadcrumbs class="inline-flex flex-wrap">
                            @foreach ($this->getActiveFilters() as $filter)
                                <flux:breadcrumbs.item separator="slash">{{ $filter }}</flux:breadcrumbs.item>
                            @endforeach
                        </flux:breadcrumbs>
                    </div>
                </div>
            </div>
        @endif

        <div class="space-y-4">
            {{-- Filters Section --}}
            <div
                id="filters-container"
                class="rounded-lg border border-gray-700 bg-gray-900 p-6 shadow-sm"
            >
                <div class="mb-4 flex items-center justify-between">
                    <h3 class="text-lg font-semibold text-gray-100">Filters</h3>
                    <flux:button
                        wire:click="resetFilters"
                        variant="outline"
                        size="sm"
                        icon="x-mark"
                    >
                        Clear All
                    </flux:button>
                </div>

                <div class="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6">
                    {{-- Search Filter --}}
                    <div>
                        <flux:label
                            for="search"
                            class="text-xs"
                        >Search</flux:label>
                        <flux:input
                            type="text"
                            wire:model.live.debounce.300ms="search"
                            id="search"
                            placeholder="Search action data..."
                            size="sm"
                        />
                    </div>

                    {{-- Event Type Filter --}}
                    <div>
                        <flux:label
                            for="eventTypeFilter"
                            class="text-xs"
                        >Action Type</flux:label>
                        <flux:select
                            wire:model.live="eventTypeFilter"
                            id="eventTypeFilter"
                            size="sm"
                            variant="listbox"
                            searchable
                        >
                            <flux:select.option value="">All Types</flux:select.option>
                            @foreach ($this->moderationEventTypes as $eventType)
                                <flux:select.option value="{{ $eventType->value }}">{{ $eventType->label() }}
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>

                    {{-- Moderator Filter --}}
                    <div>
                        <flux:label
                            for="moderatorFilter"
                            class="text-xs"
                        >Moderator</flux:label>
                        <flux:select
                            wire:model.live="moderatorFilter"
                            id="moderatorFilter"
                            size="sm"
                            variant="listbox"
                            searchable
                        >
                            <flux:select.option value="">All Moderators</flux:select.option>
                            @foreach ($this->moderators as $moderator)
                                <flux:select.option value="{{ $moderator->id }}">{{ $moderator->name }}
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>

                    {{-- Date From Filter --}}
                    <div>
                        <flux:date-picker
                            wire:model.live="dateFrom"
                            label="Date From"
                            size="sm"
                            clearable
                        />
                    </div>

                    {{-- Date To Filter --}}
                    <div>
                        <flux:date-picker
                            wire:model.live="dateTo"
                            label="Date To"
                            size="sm"
                            clearable
                        />
                    </div>

                    {{-- Report Linked Filter --}}
                    <div class="flex items-end pb-1">
                        <flux:checkbox
                            wire:model.live="reportLinkedOnly"
                            id="reportLinkedOnly"
                            label="Linked to reports"
                        />
                    </div>
                </div>
            </div>

            {{-- Actions Table --}}
            <div class="overflow-hidden rounded-lg border border-gray-700 bg-gray-900 shadow-sm">
                <div class="border-b border-gray-700 p-6">
                    <h3 class="text-lg font-semibold text-gray-100">
                        Actions ({{ number_format($this->actions->total()) }})
                    </h3>
                </div>

                {{-- Top Pagination --}}
                @if ($this->actions->hasPages())
                    <div class="border-b border-gray-700 bg-gray-800 px-6 py-4">
                        {{ $this->actions->links(data: ['scrollTo' => '#filters-container']) }}
                    </div>
                @endif

                <div class="w-full overflow-x-auto">
                    <table
                        class="w-full table-auto"
                        style="min-width: 1100px;"
                    >
                        <thead class="bg-gray-900">
                            <tr>
                                <th class="px-4 py-3 text-left text-xs font-medium tracking-wider text-gray-400">
                                    Action Type
                                </th>
                                <th class="px-4 py-3 text-left text-xs font-medium tracking-wider text-gray-400">
                                    Target
                                </th>
                                <th class="px-4 py-3 text-left text-xs font-medium tracking-wider text-gray-400">
                                    Reason
                                </th>
                                <th class="px-4 py-3 text-left text-xs font-medium tracking-wider text-gray-400">
                                    Moderator
                                </th>
                                <th class="px-4 py-3 text-left text-xs font-medium tracking-wider text-gray-400">
                                    Linked Reports
                                </th>
                                <th class="px-4 py-3 text-left text-xs font-medium tracking-wider text-gray-400">
                                    Date
                                </th>
                                <th class="px-4 py-3 text-center text-xs font-medium tracking-wider text-gray-400">
                                    Actions
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-700 bg-gray-800">
                            @forelse($this->actions as $action)
                                <x-moderation.action-row :action="$action">
                                    <x-slot:actions>
                                        @if ($action->reports->isNotEmpty())
                                            <flux:dropdown position="bottom end">
                                                <flux:button
                                                    icon="ellipsis-horizontal"
                                                    variant="ghost"
                                                    size="sm"
                                                />
                                                <flux:menu>
                                                    @foreach ($action->reports as $report)
                                                        <flux:menu.item
                                                            icon="link-slash"
                                                            wire:click="detachFromReport({{ $action->id }}, {{ $report->id }})"
                                                            wire:confirm="Are you sure you want to detach this action from Report #{{ $report->id }}?"
                                                        >
                                                            Detach from Report #{{ $report->id }}
                                                        </flux:menu.item>
                                                    @endforeach
                                                </flux:menu>
                                            </flux:dropdown>
                                        @else
                                            <span class="inline-flex items-center justify-center p-2 text-gray-600">
                                                <flux:icon
                                                    name="minus"
                                                    class="h-5 w-5"
                                                />
                                            </span>
                                        @endif
                                    </x-slot:actions>
                                </x-moderation.action-row>
                            @empty
                                <tr>
                                    <td
                                        colspan="7"
                                        class="px-6 py-12 text-center text-gray-400"
                                    >
                                        <flux:icon.shield-check class="mx-auto mb-4 h-12 w-12 text-gray-600" />
                                        <p class="text-gray-400">No moderation actions found.</p>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                {{-- Bottom Pagination --}}
                @if ($this->actions->hasPages())
                    <div class="border-t border-gray-700 px-6 py-4">
                        {{ $this->actions->links(data: ['scrollTo' => '#filters-container']) }}
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>
