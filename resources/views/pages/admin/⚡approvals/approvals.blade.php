<div>
    <x-slot:header>
        <h2 class="text-xl font-semibold leading-tight text-gray-100">{{ __('Approvals') }}</h2>
    </x-slot:header>

    <div class="max-w-page mx-auto space-y-8 px-4 py-6 sm:px-6 sm:pt-0 lg:px-8">
        @error('request')
            <flux:callout
                variant="danger"
                icon="exclamation-triangle"
                :heading="$message"
            />
        @enderror

        <section>
            <p class="mb-4 text-sm text-gray-400">
                {{ __('Requests from mod owners to show a Discord thread on their mod page.') }}
            </p>

            <div class="overflow-hidden rounded-lg border border-gray-700 bg-gray-900 shadow-sm">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-700">
                        <thead class="bg-gray-800">
                            <tr>
                                <th
                                    scope="col"
                                    class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-400"
                                >{{ __('Mod') }}</th>
                                <th
                                    scope="col"
                                    class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-400"
                                >{{ __('Owner') }}</th>
                                <th
                                    scope="col"
                                    class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-400"
                                >{{ __('Thread') }}</th>
                                <th
                                    scope="col"
                                    class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-400"
                                >{{ __('Requested') }}</th>
                                <th
                                    scope="col"
                                    class="px-6 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-400"
                                >{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-800">
                            @forelse ($this->pending as $request)
                                <tr
                                    wire:key="pending-{{ $request->id }}"
                                    class="hover:bg-gray-800/50"
                                >
                                    <td class="px-6 py-4">
                                        <a
                                            href="{{ route('mod.show', [$request->mod->id, $request->mod->slug]) }}"
                                            class="text-cyan-400 hover:underline"
                                            target="_blank"
                                        >{{ $request->mod->name }}</a>
                                    </td>
                                    <td class="px-6 py-4">
                                        @if ($request->mod->owner)
                                            <a
                                                href="{{ $request->mod->owner->profile_url }}"
                                                class="text-gray-200 hover:underline"
                                                target="_blank"
                                            >{{ $request->mod->owner->name }}</a>
                                        @else
                                            <span class="text-gray-500">{{ __('No owner') }}</span>
                                        @endif
                                    </td>
                                    <td class="space-y-1 px-6 py-4 text-sm">
                                        @if ($request->thread)
                                            <div class="flex flex-wrap items-center gap-2">
                                                <span class="text-gray-200">{{ $request->thread->name }}</span>
                                                @if ($request->thread->archived)
                                                    <flux:badge
                                                        size="sm"
                                                        color="amber"
                                                    >{{ __('Archived') }}</flux:badge>
                                                @endif
                                                @if ($request->thread->locked)
                                                    <flux:badge
                                                        size="sm"
                                                        color="amber"
                                                    >{{ __('Locked') }}</flux:badge>
                                                @endif
                                            </div>
                                            <a
                                                href="{{ $request->thread->url() }}"
                                                class="text-cyan-400 hover:underline"
                                                target="_blank"
                                                rel="noopener noreferrer"
                                            >{{ __('Open in Discord') }}</a>
                                        @else
                                            <flux:badge
                                                size="sm"
                                                color="red"
                                            >{{ __('Deleted in Discord') }}</flux:badge>
                                        @endif

                                        @if ($this->startedByOwner[$request->id] ?? false)
                                            <div class="text-green-400">{{ __('Started by the owner') }}</div>
                                        @endif

                                        @if ($this->approvedElsewhere->has($request->discord_thread_id))
                                            <div class="text-gray-400">
                                                {{ __('Also approved on') }}
                                                @foreach ($this->approvedElsewhere[$request->discord_thread_id] as $other)
                                                    <a
                                                        href="{{ route('mod.show', [$other->mod->id, $other->mod->slug]) }}"
                                                        class="text-cyan-400 hover:underline"
                                                        target="_blank"
                                                    >{{ $other->mod->name }}</a>{{ $loop->last ? '' : ',' }}
                                                @endforeach
                                            </div>
                                        @endif
                                    </td>
                                    <td class="px-6 py-4 text-sm text-gray-400">
                                        {{ $request->created_at->diffForHumans() }}
                                    </td>
                                    <td class="px-6 py-4">
                                        <div class="flex justify-end gap-2">
                                            <flux:button
                                                wire:click="approve({{ $request->id }})"
                                                variant="primary"
                                                size="sm"
                                                icon="check"
                                                :disabled="! $request->thread"
                                                data-test="approval-approve"
                                            >
                                                {{ __('Approve') }}
                                            </flux:button>
                                            <flux:button
                                                wire:click="confirm({{ $request->id }}, 'deny')"
                                                variant="danger"
                                                size="sm"
                                                icon="x-mark"
                                                data-test="approval-deny"
                                            >
                                                {{ __('Deny') }}
                                            </flux:button>
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td
                                        colspan="5"
                                        class="px-6 py-12 text-center"
                                    >
                                        <div class="flex flex-col items-center justify-center gap-2">
                                            <flux:icon.inbox class="h-12 w-12 text-gray-600" />
                                            <p class="text-gray-400">{{ __('No requests awaiting review') }}</p>
                                        </div>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        <section>
            <flux:heading
                size="lg"
                class="mb-4"
            >{{ __('History') }}</flux:heading>

            <div class="overflow-hidden rounded-lg border border-gray-700 bg-gray-900 shadow-sm">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-700">
                        <thead class="bg-gray-800">
                            <tr>
                                <th
                                    scope="col"
                                    class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-400"
                                >{{ __('Mod') }}</th>
                                <th
                                    scope="col"
                                    class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-400"
                                >{{ __('Thread') }}</th>
                                <th
                                    scope="col"
                                    class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-400"
                                >{{ __('Status') }}</th>
                                <th
                                    scope="col"
                                    class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-400"
                                >{{ __('Reviewed by') }}</th>
                                <th
                                    scope="col"
                                    class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-400"
                                >{{ __('Reason') }}</th>
                                <th
                                    scope="col"
                                    class="px-6 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-400"
                                >{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-800">
                            @forelse ($this->history as $request)
                                <tr
                                    wire:key="history-{{ $request->id }}"
                                    class="hover:bg-gray-800/50"
                                >
                                    <td class="px-6 py-4">
                                        <a
                                            href="{{ route('mod.show', [$request->mod->id, $request->mod->slug]) }}"
                                            class="text-cyan-400 hover:underline"
                                            target="_blank"
                                        >{{ $request->mod->name }}</a>
                                    </td>
                                    <td class="px-6 py-4 text-sm text-gray-200">
                                        @if ($request->thread)
                                            {{ $request->thread->name }}
                                        @else
                                            <span class="text-gray-500">{{ __('Deleted in Discord') }}</span>
                                        @endif
                                    </td>
                                    <td class="px-6 py-4">
                                        <flux:badge
                                            size="sm"
                                            :color="$request->status->badgeColor()"
                                        >{{ ucfirst($request->status->value) }}</flux:badge>
                                    </td>
                                    <td class="px-6 py-4 text-sm text-gray-300">
                                        @if ($request->reviewedBy)
                                            {{ $request->reviewedBy->name }}
                                            <div class="text-xs text-gray-500">
                                                {{ $request->reviewed_at?->diffForHumans() }}</div>
                                        @else
                                            <span class="text-gray-500">{{ __('Not applicable') }}</span>
                                        @endif
                                    </td>
                                    <td class="max-w-xs px-6 py-4 text-sm text-gray-400">{{ $request->reason }}</td>
                                    <td class="px-6 py-4">
                                        @if ($request->status === \App\Enums\ModDiscordThreadStatus::Approved)
                                            <div class="flex justify-end">
                                                <flux:button
                                                    wire:click="confirm({{ $request->id }}, 'revoke')"
                                                    variant="danger"
                                                    size="sm"
                                                    icon="arrow-uturn-left"
                                                    data-test="approval-revoke"
                                                >
                                                    {{ __('Revoke') }}
                                                </flux:button>
                                            </div>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td
                                        colspan="6"
                                        class="px-6 py-12 text-center text-gray-400"
                                    >{{ __('No decided requests yet') }}</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                @if ($this->history->hasPages())
                    <div class="border-t border-gray-700 px-6 py-4">
                        {{ $this->history->links() }}
                    </div>
                @endif
            </div>
        </section>
    </div>

    <flux:modal
        wire:model.self="showDecisionModal"
        class="md:w-[500px]"
    >
        <div class="flex flex-col gap-4">
            <flux:heading size="lg">
                {{ $decision === 'revoke' ? __('Revoke this approval?') : __('Deny this request?') }}
            </flux:heading>

            @error('request')
                <flux:callout
                    variant="danger"
                    icon="exclamation-triangle"
                    :heading="$message"
                />
            @enderror

            <flux:textarea
                wire:model="reason"
                label="{{ __('Reason') }}"
                badge="Required"
                rows="3"
            />

            @if ($this->selectedRequest)
                <x-moderation.report-picker :target="$this->selectedRequest->mod" />
            @endif

            <div class="flex justify-end gap-2">
                <flux:button
                    variant="ghost"
                    wire:click="cancel"
                >{{ __('Cancel') }}</flux:button>
                <flux:button
                    wire:click="{{ $decision === 'revoke' ? 'revoke' : 'deny' }}"
                    x-bind:disabled="!$wire.reason.trim()"
                    variant="danger"
                    data-test="approval-decide"
                >{{ __('Confirm') }}</flux:button>
            </div>
        </div>
    </flux:modal>
</div>
