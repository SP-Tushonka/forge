<div x-data="{
    menuLoaded: $wire.entangle('menuOpen').live
}">
    <flux:dropdown
        position="bottom"
        align="end"
        class="absolute right-4 top-4 sm:right-6 sm:top-6"
    >
        <flux:button
            icon="cog-8-tooth"
            size="sm"
            x-on:click="if (!menuLoaded) { $wire.loadMenu(); }"
        />
        <flux:menu>
            @if ($this->menuOpen)
                @if ($this->permissions['viewActions'] ?? false)
                    <flux:menu.group heading="Author Actions">
                        @if ($this->permissions['update'] ?? false)
                            <flux:menu.item
                                href="{{ route('addon.version.edit', [$this->addonId, $this->versionId]) }}"
                                icon="pencil"
                            >Edit Version</flux:menu.item>
                        @endif
                        @if ($this->permissions['submitVerification'] ?? false)
                            <flux:menu.item
                                wire:click="submitVerification"
                                icon="shield-check"
                            >{{ $this->version->verification_status === null ? 'Submit for Verification' : 'Resubmit Verification' }}
                            </flux:menu.item>
                        @endif
                        @if ($this->versionPublished)
                            @if ($this->permissions['unpublish'] ?? false)
                                <flux:modal.trigger name="addon-version-action-unpublish-{{ $this->versionId }}">
                                    <flux:menu.item
                                        x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false"
                                        icon="eye-slash"
                                    >Unpublish Version</flux:menu.item>
                                </flux:modal.trigger>
                            @endif
                        @else
                            @if ($this->permissions['publish'] ?? false)
                                <flux:modal.trigger name="addon-version-action-publish-{{ $this->versionId }}">
                                    <flux:menu.item
                                        x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false"
                                        icon="eye"
                                    >Publish Version</flux:menu.item>
                                </flux:modal.trigger>
                            @endif
                        @endif
                        @if (($this->permissions['delete'] ?? false) && $this->lockedByCheck)
                            <flux:menu.item
                                icon="lock-closed"
                                disabled
                            >{{ __('Being checked, try again in a moment.') }}</flux:menu.item>
                        @elseif ($this->permissions['delete'] ?? false)
                            <flux:modal.trigger name="addon-version-action-delete-{{ $this->versionId }}">
                                <flux:menu.item
                                    x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false; {{ App\View\Components\Moderation\WarnPicker::RESET_JS }}"
                                    icon="trash"
                                    variant="danger"
                                >Delete Version</flux:menu.item>
                            </flux:modal.trigger>
                        @endif
                    </flux:menu.group>
                @endif
                @if ($this->permissions['isModOrAdmin'] ?? false)
                    <flux:menu.group heading="{{ auth()->user()->role->name }} Actions">
                        @if ($this->permissions['update'] ?? false)
                            <flux:menu.item
                                href="{{ route('addon.version.edit', [$this->addonId, $this->versionId]) }}"
                                icon="pencil"
                            >Edit Version</flux:menu.item>
                        @endif
                        @if ($this->permissions['submitVerification'] ?? false)
                            <flux:menu.item
                                wire:click="submitVerification"
                                icon="shield-check"
                            >{{ $this->version->verification_status === null ? 'Submit for Verification' : 'Resubmit Verification' }}
                            </flux:menu.item>
                        @endif
                        @if ($this->versionDisabled)
                            @if ($this->permissions['enable'] ?? false)
                                <flux:modal.trigger name="addon-version-action-enable-{{ $this->versionId }}">
                                    <flux:menu.item
                                        x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false"
                                        icon="eye"
                                    >Enable Version</flux:menu.item>
                                </flux:modal.trigger>
                            @endif
                        @else
                            @if ($this->permissions['disable'] ?? false)
                                <flux:modal.trigger name="addon-version-action-disable-{{ $this->versionId }}">
                                    <flux:menu.item
                                        x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false; {{ App\View\Components\Moderation\WarnPicker::RESET_JS }}"
                                        icon="eye-slash"
                                    >Disable Version</flux:menu.item>
                                </flux:modal.trigger>
                            @endif
                        @endif
                        @if ($this->permissions['delete'] ?? false)
                            <flux:modal.trigger name="addon-version-action-delete-{{ $this->versionId }}">
                                <flux:menu.item
                                    x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false; {{ App\View\Components\Moderation\WarnPicker::RESET_JS }}"
                                    icon="trash"
                                    variant="danger"
                                >Delete Version</flux:menu.item>
                            </flux:modal.trigger>
                        @endif
                    </flux:menu.group>
                @endif
            @else
                <flux:menu.item disabled>Loading...</flux:menu.item>
            @endif
        </flux:menu>
    </flux:dropdown>

    {{-- Modals --}}
    <x-moderation.confirm-modal
        :link-report="$this->showModerationReason && $this->menuOpen"
        :report-target="$this->version"
        name="addon-version-action-enable-{{ $this->versionId }}"
        icon="eye"
        color="green"
        :heading="__('Enable Addon Version')"
        :subheading="__('Make version available')"
        :confirm-label="__('Enable')"
        confirm="$wire.enable()"
        :reason="$this->showModerationReason ? 'required' : null"
        :user-message="$this->showModerationUserMessage"
    >
        <flux:text class="text-sm text-gray-300">
            Are you sure you want to enable version "{{ $this->versionNumber }}" of the
            "{{ $this->version->addon->name ?? 'Unknown' }}" addon?
        </flux:text>
        <flux:text class="text-sm text-gray-300">
            This will allow visitors to view and download the version.
        </flux:text>
    </x-moderation.confirm-modal>

    <x-moderation.confirm-modal
        :link-report="$this->showModerationReason && $this->menuOpen"
        :report-target="$this->version"
        :warn="$this->showModerationReason && $this->menuOpen"
        name="addon-version-action-disable-{{ $this->versionId }}"
        icon="eye-slash"
        color="amber"
        :heading="__('Disable Addon Version')"
        :subheading="__('Hide version from visitors')"
        :confirm-label="__('Disable')"
        confirm="$wire.disable()"
        :reason="$this->showModerationReason ? 'required' : null"
        :user-message="$this->showModerationUserMessage"
    >
        <flux:text class="text-sm text-gray-300">
            Are you sure you want to disable version "{{ $this->versionNumber }}" of the
            "{{ $this->version->addon->name ?? 'Unknown' }}" addon?
        </flux:text>
        <flux:text class="text-sm text-gray-300">
            This will prevent visitors from viewing or downloading the version.
        </flux:text>
    </x-moderation.confirm-modal>

    <x-moderation.confirm-modal
        :link-report="$this->showModerationReason && $this->menuOpen"
        :report-target="$this->version"
        :warn="$this->showModerationReason && $this->menuOpen"
        name="addon-version-action-delete-{{ $this->versionId }}"
        icon="trash"
        color="red"
        :heading="__('Delete Addon Version')"
        :subheading="__('Permanent deletion')"
        :confirm-label="__('Delete')"
        :confirm="'$wire.$parent.deleteAddonVersion(' .
            $this->versionId .
            ', $wire.moderationReason, $wire.moderationUserMessage, $wire.moderationReportId, $wire.moderationResolveReport, $wire.moderationWarn, $wire.moderationWarnUserId); $wire.moderationReportId = null; $wire.moderationResolveReport = false; ' .
            App\View\Components\Moderation\WarnPicker::RESET_JS"
        :reason="$this->showModerationReason ? 'required' : null"
        :user-message="$this->showModerationUserMessage"
        danger-note="This action cannot be undone"
    >
        <flux:text class="text-sm text-gray-300">
            Are you sure you want to delete version "{{ $this->versionNumber }}" of the
            "{{ $this->version->addon->name ?? 'Unknown' }}" addon?
        </flux:text>

        <div class="rounded-lg border border-amber-700 bg-amber-950/30 p-4">
            <div class="flex items-start gap-3">
                <flux:icon
                    name="exclamation-triangle"
                    class="mt-0.5 h-5 w-5 flex-shrink-0 text-amber-600"
                />
                <div>
                    <flux:text class="text-sm font-medium text-amber-200">
                        {{ __('Attention!') }}
                    </flux:text>
                    <flux:text class="mt-1 text-sm text-amber-300">
                        The addon version will be permanently deleted, along with all data tied directly to the
                        version. If this isn't necessary you should simply disable the version instead.
                    </flux:text>
                </div>
            </div>
        </div>
    </x-moderation.confirm-modal>

    <x-moderation.confirm-modal
        :link-report="$this->showModerationReason && $this->menuOpen"
        :report-target="$this->version"
        name="addon-version-action-publish-{{ $this->versionId }}"
        icon="eye"
        color="green"
        :heading="__('Publish Addon Version')"
        :subheading="__('Make version available')"
        :confirm-label="__('Publish')"
        confirm="$wire.publish()"
        :reason="$this->showModerationReason ? 'optional' : null"
    >
        <flux:text class="text-sm text-gray-300">
            Select the date and time version "{{ $this->versionNumber }}" of the
            "{{ $this->version->addon->name ?? 'Unknown' }}" addon will be published.
        </flux:text>

        <flux:field>
            <flux:label>{{ __('Publish Date') }}</flux:label>
            <flux:description>
                {!! __('Select the date and time the version will be published.') !!}
                @if (auth()->user()?->timezone === null)
                    <flux:callout
                        icon="exclamation-triangle"
                        color="orange"
                        inline="inline"
                        class="my-2"
                    >
                        <flux:callout.text>
                            You have not selected a timezone for your account. The published date will be
                            interpreted as a UTC date. You can <a
                                href="/user/profile"
                                class="text-white underline transition-colors hover:text-cyan-200"
                            >edit your profile</a> to set a specific timezone.
                        </flux:callout.text>
                    </flux:callout>
                @else
                    {{ __('Your timezone is set to :timezone.', ['timezone' => auth()->user()?->timezone]) }}
                @endif
            </flux:description>
            <div class="flex items-center gap-2">
                <flux:date-picker
                    wire:model="publishedAtDate"
                    clearable
                />
                <flux:time-picker
                    wire:model="publishedAtTime"
                    clearable
                />
                @if (auth()->user()?->timezone !== null)
                    <flux:button
                        size="sm"
                        variant="outline"
                        @click="$wire.set('publishedAtDate', '{{ now()->format('Y-m-d') }}'); $wire.set('publishedAtTime', '{{ now()->format('H:i') }}')"
                    >Now</flux:button>
                @endif
            </div>
        </flux:field>
    </x-moderation.confirm-modal>

    <x-moderation.confirm-modal
        :link-report="$this->showModerationReason && $this->menuOpen"
        :report-target="$this->version"
        name="addon-version-action-unpublish-{{ $this->versionId }}"
        icon="eye-slash"
        color="amber"
        :heading="__('Unpublish Addon Version')"
        :subheading="__('Hide version from visitors')"
        :confirm-label="__('Unpublish')"
        confirm="$wire.unpublish()"
        :reason="$this->showModerationReason ? 'optional' : null"
    >
        <flux:text class="text-sm text-gray-300">
            Are you sure you want to unpublish version "{{ $this->versionNumber }}" of the
            "{{ $this->version->addon->name ?? 'Unknown' }}" addon?
        </flux:text>
        <flux:text class="text-sm text-gray-300">
            This will remove the published date and prevent visitors from viewing or downloading the version.
        </flux:text>
    </x-moderation.confirm-modal>
</div>
