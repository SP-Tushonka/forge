<div x-data="{
    menuLoaded: $wire.entangle('menuOpen').live
}">
    <flux:dropdown
        position="bottom"
        align="end"
    >
        <flux:button
            icon="ellipsis-horizontal"
            size="sm"
            variant="ghost"
            x-on:click="if (!menuLoaded) { $wire.loadMenu(); }"
        />
        <flux:menu>
            @if ($this->menuOpen)
                @if ($this->permissions['update'] ?? false)
                    <flux:menu.item
                        icon="pencil"
                        x-on:click="$dispatch('open-build-form', { versionId: {{ $this->versionId }}, buildId: {{ $this->buildId }} })"
                    >Edit Build</flux:menu.item>
                @endif
                @if ($this->buildDisabled)
                    @if ($this->permissions['enable'] ?? false)
                        <flux:modal.trigger name="mod-build-action-enable-{{ $this->buildId }}">
                            <flux:menu.item icon="eye">Enable Build</flux:menu.item>
                        </flux:modal.trigger>
                    @endif
                @else
                    @if ($this->permissions['disable'] ?? false)
                        <flux:modal.trigger name="mod-build-action-disable-{{ $this->buildId }}">
                            <flux:menu.item icon="eye-slash">Disable Build</flux:menu.item>
                        </flux:modal.trigger>
                    @endif
                @endif
                @if ($this->permissions['delete'] ?? false)
                    <flux:modal.trigger name="mod-build-action-remove-{{ $this->buildId }}">
                        <flux:menu.item
                            icon="trash"
                            variant="danger"
                        >Remove Build</flux:menu.item>
                    </flux:modal.trigger>
                @endif
            @else
                <flux:menu.item disabled>Loading...</flux:menu.item>
            @endif
        </flux:menu>
    </flux:dropdown>

    <flux:modal
        name="mod-build-action-enable-{{ $this->buildId }}"
        class="text-left md:w-[500px] lg:w-[600px]"
    >
        <div class="space-y-0">
            <div class="mb-6 border-b border-gray-700 pb-6">
                <div class="flex items-center gap-3">
                    <flux:icon
                        name="eye"
                        class="h-8 w-8 text-green-600"
                    />
                    <div>
                        <flux:heading
                            size="xl"
                            class="text-gray-100"
                        >
                            {{ __('Enable Build') }}
                        </flux:heading>
                        <flux:text class="mt-1 text-sm text-gray-400">
                            {{ __('Make build available') }}
                        </flux:text>
                    </div>
                </div>
            </div>

            <div class="space-y-4">
                <flux:text class="text-sm text-gray-300">
                    Are you sure you want to enable the {{ $this->buildLabel }} build of version
                    "{{ $this->versionNumber }}" of the "{{ $this->build->modVersion->mod->name ?? 'Unknown' }}" mod?
                </flux:text>

                @if ($this->showModerationReason)
                    <flux:textarea
                        wire:model="moderationReason"
                        label="{{ __('Reason') }}"
                        badge="Required"
                        placeholder="{{ __('Enter reason for this action...') }}"
                        rows="3"
                    />
                @endif
                @if ($this->showModerationUserMessage)
                    <x-moderation.user-message-field model="moderationUserMessage" />
                @endif
            </div>

            <div class="mt-6 flex items-center justify-end gap-3 border-t border-gray-700 pt-6">
                <flux:button
                    x-on:click="$wire.moderationReason = ''; $wire.moderationUserMessage = ''; $flux.modal('mod-build-action-enable-{{ $this->buildId }}').close()"
                    variant="outline"
                    size="sm"
                >
                    {{ __('Cancel') }}
                </flux:button>
                <flux:button
                    x-on:click="$flux.modal('mod-build-action-enable-{{ $this->buildId }}').close(); $wire.enable()"
                    x-bind:disabled="({{ $this->showModerationReason ? 'true' : 'false' }} && !$wire.moderationReason.trim()) || (
                        {{ $this->showModerationUserMessage ? 'true' : 'false' }} && !$wire.moderationUserMessage
                        .trim())"
                    variant="primary"
                    size="sm"
                    icon="eye"
                    class="bg-green-600 text-white hover:bg-green-700"
                >
                    {{ __('Enable') }}
                </flux:button>
            </div>
        </div>
    </flux:modal>

    <flux:modal
        name="mod-build-action-disable-{{ $this->buildId }}"
        class="text-left md:w-[500px] lg:w-[600px]"
    >
        <div class="space-y-0">
            <div class="mb-6 border-b border-gray-700 pb-6">
                <div class="flex items-center gap-3">
                    <flux:icon
                        name="eye-slash"
                        class="h-8 w-8 text-amber-600"
                    />
                    <div>
                        <flux:heading
                            size="xl"
                            class="text-gray-100"
                        >
                            {{ __('Disable Build') }}
                        </flux:heading>
                        <flux:text class="mt-1 text-sm text-gray-400">
                            {{ __('Hide build from visitors') }}
                        </flux:text>
                    </div>
                </div>
            </div>

            <div class="space-y-4">
                <flux:text class="text-sm text-gray-300">
                    Are you sure you want to disable the {{ $this->buildLabel }} build of version
                    "{{ $this->versionNumber }}" of the "{{ $this->build->modVersion->mod->name ?? 'Unknown' }}" mod?
                </flux:text>
                <flux:text class="text-sm text-gray-300">
                    This will prevent visitors from downloading this build. The other builds of
                    {{ $this->versionNumber }} stay available.
                </flux:text>

                @if ($this->showModerationReason)
                    <flux:textarea
                        wire:model="moderationReason"
                        label="{{ __('Reason') }}"
                        badge="Required"
                        placeholder="{{ __('Enter reason for this action...') }}"
                        rows="3"
                    />
                @endif
                @if ($this->showModerationUserMessage)
                    <x-moderation.user-message-field model="moderationUserMessage" />
                @endif
            </div>

            <div class="mt-6 flex items-center justify-end gap-3 border-t border-gray-700 pt-6">
                <flux:button
                    x-on:click="$wire.moderationReason = ''; $wire.moderationUserMessage = ''; $flux.modal('mod-build-action-disable-{{ $this->buildId }}').close()"
                    variant="outline"
                    size="sm"
                >
                    {{ __('Cancel') }}
                </flux:button>
                <flux:button
                    x-on:click="$flux.modal('mod-build-action-disable-{{ $this->buildId }}').close(); $wire.disable()"
                    x-bind:disabled="({{ $this->showModerationReason ? 'true' : 'false' }} && !$wire.moderationReason.trim()) || (
                        {{ $this->showModerationUserMessage ? 'true' : 'false' }} && !$wire.moderationUserMessage
                        .trim())"
                    variant="primary"
                    size="sm"
                    icon="eye-slash"
                    class="bg-amber-600 text-white hover:bg-amber-700"
                >
                    {{ __('Disable') }}
                </flux:button>
            </div>
        </div>
    </flux:modal>

    <flux:modal
        name="mod-build-action-remove-{{ $this->buildId }}"
        class="text-left md:w-[500px] lg:w-[600px]"
    >
        <div class="space-y-0">
            <div class="mb-6 border-b border-gray-700 pb-6">
                <div class="flex items-center gap-3">
                    <flux:icon
                        name="trash"
                        class="h-8 w-8 text-red-600"
                    />
                    <div>
                        <flux:heading
                            size="xl"
                            class="text-gray-100"
                        >
                            {{ __('Remove Build') }}
                        </flux:heading>
                        <flux:text class="mt-1 text-sm text-gray-400">
                            {{ __('Permanent deletion') }}
                        </flux:text>
                    </div>
                </div>
            </div>

            <div class="space-y-4">
                <flux:text class="text-sm text-gray-300">
                    Are you sure you want to remove the {{ $this->buildLabel }} build of version
                    "{{ $this->versionNumber }}" of the "{{ $this->build->modVersion->mod->name ?? 'Unknown' }}" mod?
                </flux:text>
                <flux:text class="text-sm text-gray-300">
                    Its download link stops working and its downloads are taken off the version's total.
                </flux:text>

                @if ($this->showModerationReason)
                    <flux:textarea
                        wire:model="moderationReason"
                        label="{{ __('Reason') }}"
                        badge="Required"
                        placeholder="{{ __('Enter reason for this action...') }}"
                        rows="3"
                    />
                @endif
                @if ($this->showModerationUserMessage)
                    <x-moderation.user-message-field model="moderationUserMessage" />
                @endif
            </div>

            <div class="mt-6 flex items-center justify-between border-t border-gray-700 pt-6">
                <div class="flex items-center text-xs text-red-400">
                    <flux:icon
                        name="shield-exclamation"
                        class="mr-2 h-4 w-4 flex-shrink-0"
                    />
                    <span class="leading-tight">
                        {{ __('This action cannot be undone') }}
                    </span>
                </div>

                <div class="flex gap-3">
                    <flux:button
                        x-on:click="$wire.moderationReason = ''; $wire.moderationUserMessage = ''; $flux.modal('mod-build-action-remove-{{ $this->buildId }}').close()"
                        variant="outline"
                        size="sm"
                    >
                        {{ __('Cancel') }}
                    </flux:button>
                    <flux:button
                        x-on:click="$flux.modal('mod-build-action-remove-{{ $this->buildId }}').close(); $wire.remove()"
                        x-bind:disabled="({{ $this->showModerationReason ? 'true' : 'false' }} && !$wire.moderationReason.trim()) || (
                            {{ $this->showModerationUserMessage ? 'true' : 'false' }} && !$wire.moderationUserMessage
                            .trim())"
                        variant="primary"
                        size="sm"
                        icon="trash"
                        class="bg-red-600 text-white hover:bg-red-700"
                    >
                        {{ __('Remove') }}
                    </flux:button>
                </div>
            </div>
        </div>
    </flux:modal>
</div>
