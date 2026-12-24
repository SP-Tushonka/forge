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
                @if ((($this->permissions['update'] ?? false) || ($this->permissions['delete'] ?? false)) && $this->lockedByCheck)
                    <flux:menu.item
                        icon="lock-closed"
                        disabled
                    >{{ __('Being checked, try again in a moment.') }}</flux:menu.item>
                @endif
                @if (($this->permissions['update'] ?? false) && !$this->lockedByCheck)
                    <flux:menu.item
                        icon="pencil"
                        x-on:click="$dispatch('open-build-form', { versionId: {{ $this->versionId }}, buildId: {{ $this->buildId }} })"
                    >Edit Build</flux:menu.item>
                @endif
                @if ($this->buildDisabled)
                    @if ($this->permissions['enable'] ?? false)
                        <flux:modal.trigger name="mod-build-action-enable-{{ $this->buildId }}">
                            <flux:menu.item
                                x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false"
                                icon="eye"
                            >Enable Build</flux:menu.item>
                        </flux:modal.trigger>
                    @endif
                @else
                    @if ($this->permissions['disable'] ?? false)
                        <flux:modal.trigger name="mod-build-action-disable-{{ $this->buildId }}">
                            <flux:menu.item
                                x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false; {{ App\View\Components\Moderation\WarnPicker::RESET_JS }}"
                                icon="eye-slash"
                            >Disable Build</flux:menu.item>
                        </flux:modal.trigger>
                    @endif
                @endif
                @if (($this->permissions['delete'] ?? false) && !$this->lockedByCheck)
                    <flux:modal.trigger name="mod-build-action-remove-{{ $this->buildId }}">
                        <flux:menu.item
                            x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false; {{ App\View\Components\Moderation\WarnPicker::RESET_JS }}"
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

    <x-moderation.confirm-modal
        :link-report="$this->showModerationReason && $this->menuOpen"
        :report-target="$this->build"
        name="mod-build-action-enable-{{ $this->buildId }}"
        class="text-left"
        icon="eye"
        color="green"
        :heading="__('Enable Build')"
        :subheading="__('Make build available')"
        :confirm-label="__('Enable')"
        confirm="$wire.enable()"
        :reason="$this->showModerationReason ? 'required' : null"
        :user-message="$this->showModerationUserMessage"
    >
        <flux:text class="text-sm text-gray-300">
            Are you sure you want to enable the {{ $this->buildLabel }} build of version
            "{{ $this->versionNumber }}" of the "{{ $this->build->modVersion->mod->name ?? 'Unknown' }}" mod?
        </flux:text>
    </x-moderation.confirm-modal>

    <x-moderation.confirm-modal
        :link-report="$this->showModerationReason && $this->menuOpen"
        :report-target="$this->build"
        :warn="$this->showModerationReason && $this->menuOpen"
        name="mod-build-action-disable-{{ $this->buildId }}"
        class="text-left"
        icon="eye-slash"
        color="amber"
        :heading="__('Disable Build')"
        :subheading="__('Hide build from visitors')"
        :confirm-label="__('Disable')"
        confirm="$wire.disable()"
        :reason="$this->showModerationReason ? 'required' : null"
        :user-message="$this->showModerationUserMessage"
    >
        <flux:text class="text-sm text-gray-300">
            Are you sure you want to disable the {{ $this->buildLabel }} build of version
            "{{ $this->versionNumber }}" of the "{{ $this->build->modVersion->mod->name ?? 'Unknown' }}" mod?
        </flux:text>
        <flux:text class="text-sm text-gray-300">
            This will prevent visitors from downloading this build. The other builds of
            {{ $this->versionNumber }} stay available.
        </flux:text>
    </x-moderation.confirm-modal>

    <x-moderation.confirm-modal
        :link-report="$this->showModerationReason && $this->menuOpen"
        :report-target="$this->build"
        :warn="$this->showModerationReason && $this->menuOpen"
        name="mod-build-action-remove-{{ $this->buildId }}"
        class="text-left"
        icon="trash"
        color="red"
        :heading="__('Remove Build')"
        :subheading="__('Permanent deletion')"
        :confirm-label="__('Remove')"
        confirm="$wire.remove()"
        :reason="$this->showModerationReason ? 'required' : null"
        :user-message="$this->showModerationUserMessage"
        danger-note="This action cannot be undone"
    >
        <flux:text class="text-sm text-gray-300">
            Are you sure you want to remove the {{ $this->buildLabel }} build of version
            "{{ $this->versionNumber }}" of the "{{ $this->build->modVersion->mod->name ?? 'Unknown' }}" mod?
        </flux:text>
        <flux:text class="text-sm text-gray-300">
            Its download link stops working and its downloads are taken off the version's total.
        </flux:text>
    </x-moderation.confirm-modal>
</div>
