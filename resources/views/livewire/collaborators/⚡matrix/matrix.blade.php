@php
    $subject = $this->subject;
    $columns = $this->columns;
    $canEdit = $this->canEdit;
    $manage = App\Enums\CollaboratorPermission::ManageCollaborators;
    $warned = $this->manageWarningTargets;
    $staffRequired = $this->staffPanelRequired;
    // Staff outside the team can't confirm anything until the panel is filled in; the server validates it regardless.
    $staffGate = $staffRequired ? '!$wire.moderationReason.trim() || !$wire.moderationUserMessage.trim()' : 'false';
    $resolveGate = '$wire.moderationReportId && $wire.moderationResolveReport && !$wire.moderationReason.trim()';
    $staffGate = $this->showStaffPanel ? "{$staffGate} || ({$resolveGate})" : $staffGate;
    $excluded = array_values(
        array_unique(
            array_filter([
                $subject->owner_id,
                ...$subject->memberships->pluck('user_id'),
                ...$subject->collaboratorInvitations->pluck('user_id'),
            ]),
        ),
    );
    // The row set syncColumns compares, so the picker remounts exactly when it drops the pick.
    $pickerRows = array_keys($this->original);
    sort($pickerRows);
    $placesUsed = $subject->memberships->count() + $subject->collaboratorInvitations->count();
    $placesLimit = App\Actions\Collaborators\InviteCollaborator::TEAM_LIMIT;
@endphp

<div class="space-y-4">
    @if ($this->showStaffPanel)
        <section
            data-test="staff-panel"
            class="rounded-lg bg-gray-900 p-4 shadow-xl ring-1 ring-amber-400/40 sm:p-6"
        >
            <div class="flex items-start gap-3">
                <flux:icon.shield-exclamation class="size-6 shrink-0 text-amber-400" />
                <div class="min-w-0">
                    <flux:heading>{{ __('Staff action') }}</flux:heading>
                    <flux:text
                        size="sm"
                        class="mt-1"
                    >
                        @if ($staffRequired)
                            {{ __("You're changing this team with staff powers. Every change is logged as a moderation action with your reason, and your message goes to the owner and the people affected.") }}
                        @else
                            {{ __("Only needed when you change permissions you don't hold yourself, untick another manager's Manage collaborators, or remove a manager. That counts as a staff action: it's logged with your reason, and your message goes to the owner and the people affected.") }}
                        @endif
                    </flux:text>
                </div>
            </div>

            <div class="mt-4 grid gap-4 md:grid-cols-2">
                <flux:textarea
                    wire:model="moderationReason"
                    :label="__('Reason')"
                    :badge="$staffRequired ? __('Required') : __('Optional')"
                    :description="__('Recorded in the moderation log.')"
                    rows="3"
                />
                <flux:textarea
                    wire:model="moderationUserMessage"
                    :label="__('Message to the user')"
                    :badge="$staffRequired ? __('Required') : __('Optional')"
                    :description="__('Sent to the owner and the people affected, as a message from Moderator.')"
                    rows="3"
                />
            </div>

            <div class="mt-4">
                <x-moderation.report-picker :target="$subject" />
            </div>
        </section>
    @endif

    <section class="rounded-lg bg-gray-900 shadow-xl">
        <div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-3 p-4 sm:px-6">
            <div class="min-w-0">
                <flux:heading>{{ __('Permissions') }}</flux:heading>
                <flux:text
                    size="sm"
                    class="mt-1"
                >
                    {{ $canEdit
                        ? __('Tick a box to give that permission, untick it to take it away.')
                        : __('Only the owner and members who can manage collaborators can change these.') }}
                </flux:text>
            </div>

            @if ($canEdit)
                <div class="flex items-center gap-3">
                    <flux:tooltip>
                        <flux:text
                            size="sm"
                            class="tabular-nums"
                        >
                            {{ __(':used of :limit places used', ['used' => $placesUsed, 'limit' => $placesLimit]) }}
                        </flux:text>
                        <flux:tooltip.content>
                            {{ __("Members and pending invites take a place. The owner doesn't.") }}
                        </flux:tooltip.content>
                    </flux:tooltip>
                    @if ($placesUsed >= $placesLimit)
                        {{-- A disabled button fires no hover events, so the wrapper carries the tooltip. --}}
                        <flux:tooltip>
                            <span class="inline-flex">
                                <flux:button
                                    size="sm"
                                    icon="user-plus"
                                    disabled
                                    data-test="invite-open"
                                >{{ __('Invite') }}</flux:button>
                            </span>
                            <flux:tooltip.content>
                                {{ __('This team is full: :used of :limit places used.', ['used' => $placesUsed, 'limit' => $placesLimit]) }}
                            </flux:tooltip.content>
                        </flux:tooltip>
                    @else
                        <flux:modal.trigger name="collaborator-invite">
                            <flux:button
                                size="sm"
                                icon="user-plus"
                                data-test="invite-open"
                            >{{ __('Invite') }}</flux:button>
                        </flux:modal.trigger>
                    @endif
                </div>
            @endif
        </div>

        {{-- The table scrolls sideways inside this wrapper, never the page. Relative, so the cells' sr-only text is
             clipped here instead of widening the page. Separate borders, because collapsed ones stay behind when a
             sticky cell moves. --}}
        <div
            data-test="matrix"
            class="relative overflow-x-auto border-t border-gray-800"
        >
            <table class="w-full border-separate border-spacing-0 [&>tbody:last-child>tr:last-child>*]:border-b-0">
                <caption class="sr-only">{{ __('Who holds which permission') }}</caption>
                <thead>
                    <tr>
                        <th
                            scope="col"
                            class="sticky left-0 z-10 border-b border-r border-gray-800 border-r-gray-700 bg-gray-900 px-3 sm:px-6"
                        >
                            <span class="sr-only">{{ __('Permission') }}</span>
                        </th>
                        @foreach ($columns as $column)
                            <th
                                wire:key="head-{{ $column['key'] }}"
                                scope="col"
                                class="border-b border-gray-800 px-1 py-3 align-top font-normal sm:px-2"
                            >
                                <div class="mx-auto flex w-[4.5rem] flex-col items-center gap-1.5 text-center sm:w-24">
                                    <flux:avatar
                                        size="xs"
                                        circle
                                        :src="$column['user']->profile_photo_url"
                                        color="auto"
                                        color:seed="{{ $column['user']->id }}"
                                        :class="$column['pending'] ? 'opacity-60' : ''"
                                    />
                                    <flux:tooltip class="block w-full">
                                        <a
                                            href="{{ $column['user']->profile_url }}"
                                            @class([
                                                'block truncate text-xs hover:underline sm:text-sm',
                                                'font-semibold text-gray-100' => !$column['pending'],
                                                'italic text-gray-300' => $column['pending'],
                                            ])
                                        >{{ $column['user']->name }}</a>
                                        <flux:tooltip.content>{{ $column['user']->name }}</flux:tooltip.content>
                                    </flux:tooltip>
                                    <span class="text-xs leading-tight text-gray-400">
                                        @if ($column['you'])
                                            <span class="font-medium text-cyan-400">{{ __('You') }}</span>,
                                        @endif
                                        {{ $column['label'] }}
                                    </span>
                                </div>
                            </th>
                        @endforeach
                        {{-- Takes up the spare width, so a small team stays next to the permission names. --}}
                        <td
                            aria-hidden="true"
                            class="w-full border-b border-gray-800"
                        ></td>
                    </tr>
                </thead>

                @foreach ($this->groups as $group => $permissions)
                    <tbody wire:key="group-{{ $group }}">
                        <tr>
                            <th
                                scope="rowgroup"
                                class="sticky left-0 z-10 border-b border-r border-gray-800 border-r-gray-700 bg-gray-900 px-3 pb-2 pt-5 text-left text-sm font-semibold text-white sm:px-6"
                            >
                                <span class="flex items-center gap-2">
                                    <flux:icon
                                        :icon="$permissions[0]->groupIcon()"
                                        variant="micro"
                                        class="text-cyan-400"
                                    />
                                    {{ __($group) }}
                                </span>
                            </th>
                            <td
                                colspan="{{ count($columns) + 1 }}"
                                class="border-b border-gray-800"
                            ></td>
                        </tr>

                        @foreach ($permissions as $permission)
                            <tr wire:key="row-{{ $permission->value }}">
                                <th
                                    scope="row"
                                    class="sticky left-0 z-10 border-b border-r border-gray-800 border-r-gray-700 bg-gray-900 px-3 py-2.5 text-left text-xs font-normal text-gray-200 sm:px-6 sm:text-sm"
                                >
                                    <div class="w-24 sm:w-56">{{ $permission->label() }}</div>
                                </th>

                                @foreach ($columns as $column)
                                    @php
                                        $model = 'cells.' . $column['key'] . '.' . $permission->value;
                                        $reason = $this->lockedReason($column['key'], $permission->value);
                                        $label = __(':permission for :name', [
                                            'permission' => $permission->label(),
                                            'name' => $column['user']->name,
                                        ]);
                                    @endphp
                                    <td
                                        wire:key="cell-{{ $column['key'] }}-{{ $permission->value }}"
                                        data-test="cell-{{ $column['key'] }}-{{ $permission->value }}"
                                        @class([
                                            'border-b border-gray-800 px-1 py-2.5 text-center sm:px-2',
                                            'bg-gray-950/50' => $canEdit && $reason !== null,
                                        ])
                                    >
                                        @if (!$canEdit)
                                            @if ($column['key'] === 'owner' || ($this->original[$column['key']][$permission->value] ?? false))
                                                <flux:icon.check
                                                    variant="mini"
                                                    class="inline-block size-5 text-cyan-400"
                                                />
                                                <span class="sr-only">{{ __('Yes') }}</span>
                                            @else
                                                <span
                                                    aria-hidden="true"
                                                    class="text-gray-600"
                                                >–</span>
                                                <span class="sr-only">{{ __('No') }}</span>
                                            @endif
                                        @elseif ($reason !== null)
                                            <flux:tooltip>
                                                <span class="inline-flex align-middle opacity-60">
                                                    @if ($column['key'] === 'owner')
                                                        <flux:checkbox
                                                            checked
                                                            disabled
                                                            :aria-label="$label"
                                                        />
                                                    @else
                                                        <flux:checkbox
                                                            wire:model="{{ $model }}"
                                                            disabled
                                                            :aria-label="$label"
                                                        />
                                                    @endif
                                                </span>
                                                <flux:tooltip.content>{{ $reason }}</flux:tooltip.content>
                                            </flux:tooltip>
                                        @elseif ($permission === $manage)
                                            <flux:checkbox
                                                wire:model.live="{{ $model }}"
                                                :aria-label="$label"
                                                class="mx-auto"
                                            />
                                        @else
                                            <flux:checkbox
                                                wire:model="{{ $model }}"
                                                :aria-label="$label"
                                                class="mx-auto"
                                            />
                                        @endif
                                    </td>
                                @endforeach
                                <td
                                    aria-hidden="true"
                                    class="border-b border-gray-800"
                                ></td>
                            </tr>
                        @endforeach
                    </tbody>
                @endforeach

                @if (collect($columns)->contains(fn(array $column): bool => $column['action'] !== null))
                    <tbody>
                        <tr>
                            <th
                                scope="row"
                                class="sticky left-0 z-10 border-r border-r-gray-700 bg-gray-900 px-3 sm:px-6"
                            >
                                <span class="sr-only">{{ __('Actions') }}</span>
                            </th>
                            @foreach ($columns as $column)
                                <td
                                    wire:key="action-{{ $column['key'] }}"
                                    class="px-1 py-3 text-center sm:px-2"
                                >
                                    @if ($column['action'] !== null)
                                        <flux:modal.trigger
                                            name="collaborator-{{ $column['action'] }}-{{ $column['key'] }}"
                                        >
                                            <flux:button
                                                size="xs"
                                                variant="ghost"
                                            >
                                                {{ match ($column['action']) {
                                                    'remove' => __('Remove'),
                                                    'cancel' => __('Cancel invite'),
                                                    'leave' => __('Leave'),
                                                } }}
                                            </flux:button>
                                        </flux:modal.trigger>
                                    @endif
                                </td>
                            @endforeach
                            <td aria-hidden="true"></td>
                        </tr>
                    </tbody>
                @endif
            </table>
        </div>

        @if ($canEdit)
            <div class="space-y-4 border-t border-gray-800 p-4 sm:px-6">
                @if ($warned !== [])
                    <flux:callout
                        variant="warning"
                        icon="exclamation-triangle"
                        data-test="manage-warning"
                        class="break-words"
                    >
                        <flux:callout.heading>
                            {{ __('Giving :names Manage collaborators', [
                                'names' => collect($warned)->join(', ', ' ' . __('and') . ' '),
                            ]) }}
                        </flux:callout.heading>
                        <flux:callout.text>
                            @if ($subject->owner)
                                {{ __("They'll be able to invite people and pass on any permission they hold, this one included. Only :owner or staff can take it away again.", ['owner' => $subject->owner->name]) }}
                            @else
                                {{ __("They'll be able to invite people and pass on any permission they hold, this one included. Only staff can take it away again.") }}
                            @endif
                        </flux:callout.text>
                    </flux:callout>
                @endif

                @error('cells')
                    <flux:callout
                        variant="danger"
                        icon="x-circle"
                        data-test="save-refused"
                    >
                        <flux:callout.heading>{{ __('Nothing was saved') }}</flux:callout.heading>
                        <flux:callout.text>{{ $message }}</flux:callout.text>
                    </flux:callout>
                @enderror

                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <flux:text size="sm">
                        {{ $staffRequired
                            ? __('Nothing changes until you press Save. Staff changes need the reason and message above.')
                            : __('Nothing changes until you press Save.') }}
                    </flux:text>
                    <flux:button
                        variant="primary"
                        wire:click="save"
                        x-bind:disabled="{{ $staffGate }}"
                        data-test="save"
                        class="w-full sm:w-auto"
                    >{{ __('Save') }}</flux:button>
                </div>
            </div>
        @endif
    </section>

    @if ($canEdit)
        <flux:modal
            name="collaborator-invite"
            class="w-full md:w-[32rem]"
        >
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Invite a collaborator') }}</flux:heading>
                    <flux:text class="mt-2">
                        {{ __("They'll get a notification and an email, and join the team once they accept. Until then you can still change their boxes here.") }}
                    </flux:text>
                </div>

                <div>
                    {{-- Keyed on the team's rows, so the picker starts empty again once the invitee becomes a column.
                         Every #[Reactive] prop must be passed: a re-render syncs the ones left out to null. --}}
                    <livewire:form.user-select
                        :key="'collaborator-invite-' . implode('-', $pickerRows)"
                        :max-users="1"
                        :label="__('Invite')"
                        :placeholder="__('Search for users...')"
                        :description="''"
                        :exclude-users="$excluded"
                    />
                    <flux:error name="inviteeId" />
                </div>

                <div class="space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div
                            id="invite-boxes-label"
                            class="text-sm font-medium text-white"
                        >{{ __('Permissions to offer') }}</div>
                        <div class="flex gap-2">
                            <flux:button
                                size="xs"
                                wire:click="presetInvite('maintainer')"
                                data-test="invite-preset-maintainer"
                            >{{ __('Maintainer') }}</flux:button>
                            <flux:button
                                size="xs"
                                wire:click="presetInvite('collaborator')"
                                data-test="invite-preset-collaborator"
                            >{{ __('Collaborator') }}</flux:button>
                        </div>
                    </div>

                    <flux:checkbox.group
                        wire:model="inviteBoxes"
                        aria-labelledby="invite-boxes-label"
                        class="overflow-hidden rounded-lg border border-gray-700 bg-gray-900"
                    >
                        @foreach ($this->groups as $group => $permissions)
                            <div wire:key="invite-group-{{ $group }}">
                                <div
                                    class="flex items-center gap-2 border-b border-gray-800 px-3 pb-2 pt-4 text-sm font-semibold text-white">
                                    <flux:icon
                                        :icon="$permissions[0]->groupIcon()"
                                        variant="micro"
                                        class="text-cyan-400"
                                    />
                                    {{ __($group) }}
                                </div>
                                @foreach ($permissions as $permission)
                                    @php
                                        $offerable = in_array($permission->value, $this->grantable, true);
                                    @endphp
                                    <div
                                        wire:key="invite-row-{{ $permission->value }}"
                                        @class([
                                            'flex items-center justify-between gap-3 border-b border-gray-800 px-3 py-2 text-sm last:border-b-0',
                                            'text-gray-200' => $offerable,
                                            'bg-gray-950/50 text-gray-500' => !$offerable,
                                        ])
                                    >
                                        <span>
                                            {{ $permission->label() }}
                                            @unless ($offerable)
                                                <span class="sr-only">({{ __("You don't hold this permission") }})</span>
                                            @endunless
                                        </span>
                                        @if ($offerable)
                                            <flux:checkbox
                                                value="{{ $permission->value }}"
                                                :aria-label="$permission->label()"
                                                data-test="invite-box-{{ $permission->value }}"
                                            />
                                        @else
                                            <flux:tooltip>
                                                <span class="inline-flex opacity-60">
                                                    <flux:checkbox
                                                        value="{{ $permission->value }}"
                                                        disabled
                                                        :aria-label="$permission->label()"
                                                        data-test="invite-box-{{ $permission->value }}"
                                                    />
                                                </span>
                                                <flux:tooltip.content>{{ __("You don't hold this permission") }}
                                                </flux:tooltip.content>
                                            </flux:tooltip>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        @endforeach
                    </flux:checkbox.group>

                    <flux:callout
                        variant="warning"
                        icon="exclamation-triangle"
                        data-test="invite-manage-warning"
                        class="break-words"
                        x-cloak
                        x-show="$wire.inviteBoxes.includes('manage_collaborators')"
                    >
                        <flux:callout.heading>{{ __('Offering Manage collaborators') }}</flux:callout.heading>
                        <flux:callout.text>
                            @if ($subject->owner)
                                {{ __("They'll be able to invite people and pass on any permission they hold, this one included. Only :owner or staff can take it away again.", ['owner' => $subject->owner->name]) }}
                            @else
                                {{ __("They'll be able to invite people and pass on any permission they hold, this one included. Only staff can take it away again.") }}
                            @endif
                        </flux:callout.text>
                    </flux:callout>
                </div>

                @if ($staffRequired)
                    <flux:text size="sm">
                        {{ __('Sending uses the reason and message from the staff panel.') }}
                    </flux:text>
                @endif

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Go back') }}</flux:button>
                    </flux:modal.close>
                    <flux:button
                        variant="primary"
                        wire:click="sendInvite"
                        x-bind:disabled="{{ $staffGate }}"
                        data-test="invite-send"
                    >{{ __('Send invite') }}</flux:button>
                </div>
            </div>
        </flux:modal>
    @endif

    @foreach ($columns as $column)
        @continue($column['action'] === null)
        @php
            $modal = 'collaborator-' . $column['action'] . '-' . $column['key'];
            $name = $column['user']->name;
            [$title, $body, $confirm, $call] = match ($column['action']) {
                'remove' => [
                    __('Remove :name from the team?', ['name' => $name]),
                    __("They stop being a collaborator straight away, and we'll email them to let them know."),
                    __('Remove'),
                    'remove(' . $column['id'] . ')',
                ],
                'cancel' => [
                    __('Cancel the invite to :name?', ['name' => $name]),
                    __('The invite stops working. You can invite them again later.'),
                    __('Cancel invite'),
                    'cancelInvite(' . $column['id'] . ')',
                ],
                'leave' => [
                    __('Leave the team?'),
                    __(
                        "You'll stop being a collaborator on :subject straight away. Only someone who manages the team can invite you back.",
                        ['subject' => $subject->name],
                    ),
                    __('Leave'),
                    'leave',
                ],
            };
        @endphp
        <flux:modal
            wire:key="modal-{{ $column['key'] }}"
            :name="$modal"
            class="md:w-96"
        >
            <div class="space-y-4">
                <flux:heading
                    size="lg"
                    class="break-words"
                >{{ $title }}</flux:heading>
                <flux:text class="break-words">{{ $body }}</flux:text>

                @if ($staffRequired && $column['action'] !== 'leave')
                    <flux:text size="sm">
                        {{ __('This uses the reason and message from the staff panel.') }}
                    </flux:text>
                @endif

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Go back') }}</flux:button>
                    </flux:modal.close>
                    <flux:button
                        variant="danger"
                        wire:click="{{ $call }}"
                        x-on:click="$flux.modal('{{ $modal }}').close()"
                        x-bind:disabled="{{ $column['action'] === 'leave' ? 'false' : $staffGate }}"
                    >{{ $confirm }}</flux:button>
                </div>
            </div>
        </flux:modal>
    @endforeach
</div>
