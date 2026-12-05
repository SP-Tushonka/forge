<div>
    <x-slot name="header">
        <h2 class="text-xl font-semibold leading-tight text-gray-200">
            {{ __('Moderation History') }}:
            <a
                href="{{ $this->target->getTrackingUrl() }}"
                class="underline hover:text-gray-300"
                wire:navigate
            >{{ $this->target->getTrackingTitle() }}</a>
        </h2>
    </x-slot>

    <div class="max-w-page mx-auto px-6 lg:px-8">
        <div
            id="history-container"
            class="mt-6 overflow-hidden rounded-lg border border-gray-700 bg-gray-900 shadow-sm sm:mt-0"
        >
            <div class="flex flex-col gap-4 border-b border-gray-700 p-6 sm:flex-row sm:items-center sm:justify-between">
                <h3 class="text-lg font-semibold text-gray-100">
                    Actions ({{ number_format($this->actions->total()) }})
                </h3>

                @if ($type === 'user')
                    <div class="sm:w-64">
                        <flux:select
                            wire:model.live="hidden"
                            variant="listbox"
                            multiple
                            placeholder="Hide…"
                            size="sm"
                            data-test="history-hide-filter"
                        >
                            <flux:select.option value="mods">Mods</flux:select.option>
                            <flux:select.option value="addons">Addons</flux:select.option>
                            <flux:select.option value="comments">Comments</flux:select.option>
                            <flux:select.option value="lists">Lists</flux:select.option>
                        </flux:select>
                    </div>
                @endif
            </div>

            @if ($this->actions->hasPages())
                <div class="border-b border-gray-700 bg-gray-800 px-6 py-4">
                    {{ $this->actions->links(data: ['scrollTo' => '#history-container']) }}
                </div>
            @endif

            <div class="w-full overflow-x-auto">
                <table
                    class="w-full table-auto"
                    style="min-width: 1000px;"
                >
                    <thead class="bg-gray-900">
                        <tr>
                            <th class="px-4 py-3 text-left text-xs font-medium tracking-wider text-gray-400">Action Type
                            </th>
                            <th class="px-4 py-3 text-left text-xs font-medium tracking-wider text-gray-400">Target</th>
                            <th class="px-4 py-3 text-left text-xs font-medium tracking-wider text-gray-400">Reason</th>
                            <th class="px-4 py-3 text-left text-xs font-medium tracking-wider text-gray-400">Moderator
                            </th>
                            <th class="px-4 py-3 text-left text-xs font-medium tracking-wider text-gray-400">Linked
                                Reports</th>
                            <th class="px-4 py-3 text-left text-xs font-medium tracking-wider text-gray-400">Date</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-700 bg-gray-800">
                        @forelse ($this->actions as $action)
                            <x-moderation.action-row :action="$action" />
                        @empty
                            <tr>
                                <td
                                    colspan="6"
                                    class="px-6 py-12 text-center text-gray-400"
                                >
                                    <flux:icon.shield-check class="mx-auto mb-4 h-12 w-12 text-gray-600" />
                                    <p>No moderation actions for this {{ $type }}.</p>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if ($this->actions->hasPages())
                <div class="border-t border-gray-700 px-6 py-4">
                    {{ $this->actions->links(data: ['scrollTo' => '#history-container']) }}
                </div>
            @endif
        </div>
    </div>
</div>
