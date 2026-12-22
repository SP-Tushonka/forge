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
                @cachedCan('viewActions', $this->addon)
                    <flux:menu.group heading="Author Actions">
                        @cachedCan('update', $this->addon)
                            <flux:menu.item
                                href="{{ route('addon.edit', $this->addonId) }}"
                                icon:trailing="pencil-square"
                            >Edit Addon</flux:menu.item>
                        @endcachedCan
                        @cachedCan('viewStats', $this->addon)
                            <flux:menu.item
                                href="{{ route('addon.stats', ['addonId' => $this->addonId, 'slug' => $this->addon->slug]) }}"
                                icon:trailing="chart-bar"
                            >View Stats</flux:menu.item>
                        @endcachedCan
                        @cachedCan('viewTeam', [App\Models\Collaborator::class, $this->addon])
                            <flux:menu.item
                                href="{{ route('addon.collaborators', ['addonId' => $this->addonId, 'slug' => $this->addon->slug]) }}"
                                icon:trailing="user-group"
                            >Collaborators</flux:menu.item>
                        @endcachedCan
                        @cachedCan('create', [App\Models\AddonVersion::class, $this->addon])
                            <flux:menu.item
                                href="{{ route('addon.version.create', $this->addonId) }}"
                                icon:trailing="arrow-up-tray"
                            >Upload New Version</flux:menu.item>
                        @endcachedCan
                        @if ($this->addonPublished)
                            @cachedCan('unpublish', $this->addon)
                                <flux:modal.trigger name="addon-action-unpublish-{{ $this->addonId }}">
                                    <flux:menu.item
                                        x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false"
                                        icon:trailing="eye-slash"
                                    >Unpublish Addon</flux:menu.item>
                                </flux:modal.trigger>
                            @endcachedCan
                        @else
                            @cachedCan('publish', $this->addon)
                                <flux:modal.trigger name="addon-action-publish-{{ $this->addonId }}">
                                    <flux:menu.item
                                        x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false"
                                        icon:trailing="eye"
                                    >Publish Addon</flux:menu.item>
                                </flux:modal.trigger>
                            @endcachedCan
                        @endif
                        @cachedCan('delete', $this->addon)
                            <flux:modal.trigger name="addon-action-delete-{{ $this->addonId }}">
                                <flux:menu.item
                                    x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false; {{ App\View\Components\Moderation\WarnPicker::RESET_JS }}"
                                    icon:trailing="trash"
                                    variant="danger"
                                >Delete Addon</flux:menu.item>
                            </flux:modal.trigger>
                        @endcachedCan
                    </flux:menu.group>
                @endcachedCan
                {{-- Linking is decided on the parent mod (Manage addons), so its team may not be on this addon at all. --}}
                @unless (auth()->user()?->isModOrAdmin())
                    @cachedCan($this->addonDetached ? 'attach' : 'detach', $this->addon)
                        <flux:menu.group heading="Parent Mod Actions">
                            @if ($this->addonDetached)
                                <flux:modal.trigger name="addon-action-attach-{{ $this->addonId }}">
                                    <flux:menu.item
                                        x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false"
                                        icon:trailing="link"
                                    >Attach Addon</flux:menu.item>
                                </flux:modal.trigger>
                            @else
                                <flux:modal.trigger name="addon-action-detach-{{ $this->addonId }}">
                                    <flux:menu.item
                                        x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false"
                                        icon:trailing="link-slash"
                                    >Detach Addon</flux:menu.item>
                                </flux:modal.trigger>
                            @endif
                        </flux:menu.group>
                    @endcachedCan
                @endunless
                @if (auth()->user()?->isModOrAdmin())
                    <flux:menu.group heading="{{ auth()->user()->role->name }} Actions">
                        @cachedCan('update', $this->addon)
                            <flux:menu.item
                                href="{{ route('addon.edit', $this->addonId) }}"
                                icon:trailing="pencil-square"
                            >Edit Addon</flux:menu.item>
                        @endcachedCan
                        @unless ($this->addon->isCollaborator(auth()->user()))
                            @cachedCan('viewStats', $this->addon)
                                <flux:menu.item
                                    href="{{ route('addon.stats', ['addonId' => $this->addonId, 'slug' => $this->addon->slug]) }}"
                                    icon:trailing="chart-bar"
                                >View Stats</flux:menu.item>
                            @endcachedCan
                            @cachedCan('viewTeam', [App\Models\Collaborator::class, $this->addon])
                                <flux:menu.item
                                    href="{{ route('addon.collaborators', ['addonId' => $this->addonId, 'slug' => $this->addon->slug]) }}"
                                    icon:trailing="user-group"
                                >Collaborators</flux:menu.item>
                            @endcachedCan
                        @endunless
                        @can('viewAny', \App\Models\Report::class)
                            <flux:menu.item
                                href="{{ route('moderation-history', ['type' => 'addon', 'id' => $this->addonId]) }}"
                                icon:trailing="clock"
                            >Moderation History</flux:menu.item>
                        @endcan
                        @if ($this->addonDisabled)
                            @cachedCan('enable', $this->addon)
                                <flux:modal.trigger name="addon-action-enable-{{ $this->addonId }}">
                                    <flux:menu.item
                                        x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false"
                                        icon:trailing="eye"
                                    >Enable Addon</flux:menu.item>
                                </flux:modal.trigger>
                            @endcachedCan
                        @else
                            @cachedCan('disable', $this->addon)
                                <flux:modal.trigger name="addon-action-disable-{{ $this->addonId }}">
                                    <flux:menu.item
                                        x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false; {{ App\View\Components\Moderation\WarnPicker::RESET_JS }}"
                                        icon:trailing="eye-slash"
                                    >Disable Addon</flux:menu.item>
                                </flux:modal.trigger>
                            @endcachedCan
                        @endif
                        @if ($this->addonDetached)
                            @cachedCan('attach', $this->addon)
                                <flux:modal.trigger name="addon-action-attach-{{ $this->addonId }}">
                                    <flux:menu.item
                                        x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false"
                                        icon:trailing="link"
                                    >Attach Addon</flux:menu.item>
                                </flux:modal.trigger>
                            @endcachedCan
                        @else
                            @cachedCan('detach', $this->addon)
                                <flux:modal.trigger name="addon-action-detach-{{ $this->addonId }}">
                                    <flux:menu.item
                                        x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false"
                                        icon:trailing="link-slash"
                                    >Detach Addon</flux:menu.item>
                                </flux:modal.trigger>
                            @endcachedCan
                        @endif
                        @cachedCan('delete', $this->addon)
                            <flux:modal.trigger name="addon-action-delete-{{ $this->addonId }}">
                                <flux:menu.item
                                    x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false; {{ App\View\Components\Moderation\WarnPicker::RESET_JS }}"
                                    icon:trailing="trash"
                                    variant="danger"
                                >Delete Addon</flux:menu.item>
                            </flux:modal.trigger>
                        @endcachedCan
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
        :report-target="$this->addon"
        :warn="$this->showModerationReason && $this->menuOpen"
        name="addon-action-disable-{{ $this->addonId }}"
        icon="eye-slash"
        color="amber"
        :heading="__('Disable Addon')"
        :subheading="__('Hide from visitors')"
        :confirm-label="__('Disable')"
        confirm="$wire.disable()"
        :reason="$this->showModerationReason ? 'required' : null"
        :user-message="$this->showModerationUserMessage"
    >
        <flux:text class="text-sm text-gray-300">
            Are you sure you want to disable the "{{ $this->addonName }}" addon?
        </flux:text>
        <flux:text class="text-sm text-gray-300">
            This will prevent visitors on the site from seeing the addon.
        </flux:text>
    </x-moderation.confirm-modal>

    <x-moderation.confirm-modal
        :link-report="$this->showModerationReason && $this->menuOpen"
        :report-target="$this->addon"
        name="addon-action-enable-{{ $this->addonId }}"
        icon="eye"
        color="green"
        :heading="__('Enable Addon')"
        :subheading="__('Make visible to visitors')"
        :confirm-label="__('Enable')"
        confirm="$wire.enable()"
        :reason="$this->showModerationReason ? 'required' : null"
        :user-message="$this->showModerationUserMessage"
    >
        <flux:text class="text-sm text-gray-300">
            Are you sure you want to enable the "{{ $this->addonName }}" addon?
        </flux:text>
        <flux:text class="text-sm text-gray-300">
            This will allow visitors on the site to see the addon.
        </flux:text>
    </x-moderation.confirm-modal>

    <x-moderation.confirm-modal
        :link-report="$this->showModerationReason && $this->menuOpen"
        :report-target="$this->addon"
        :warn="$this->showModerationReason && $this->menuOpen"
        name="addon-action-delete-{{ $this->addonId }}"
        icon="trash"
        color="red"
        :heading="__('Delete Addon')"
        :subheading="__('Permanent deletion')"
        :confirm-label="__('Delete')"
        :confirm="'$wire.$parent.deleteAddon(' .
            $this->addonId .
            ', \'' .
            $routeName .
            '\', $wire.moderationReason, $wire.moderationUserMessage, $wire.moderationReportId, $wire.moderationResolveReport, $wire.moderationWarn, $wire.moderationWarnUserId); $wire.moderationReportId = null; $wire.moderationResolveReport = false; ' .
            App\View\Components\Moderation\WarnPicker::RESET_JS"
        :reason="$this->showModerationReason ? 'required' : null"
        :user-message="$this->showModerationUserMessage"
        danger-note="This action cannot be undone"
    >
        <flux:text class="text-sm text-gray-300">
            Are you sure you want to delete the "{{ $this->addonName }}" addon?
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
                        The addon will be permanently deleted, along with all addon versions, addon comments, and any
                        other data tied directly to the addon. If this isn't necessary, you should simply disable
                        the addon instead.
                    </flux:text>
                </div>
            </div>
        </div>
    </x-moderation.confirm-modal>

    <x-moderation.confirm-modal
        :link-report="$this->showModerationReason && $this->menuOpen"
        :report-target="$this->addon"
        name="addon-action-publish-{{ $this->addonId }}"
        icon="eye"
        color="green"
        :heading="__('Publish Addon')"
        :subheading="__('Make visible to visitors')"
        :confirm-label="__('Publish')"
        confirm="$wire.publish()"
        :reason="$this->showModerationReason ? 'optional' : null"
    >
        <flux:text class="text-sm text-gray-300">
            Select the date and time the addon "{{ $this->addonName }}" will be published. If the addon is not
            published, it will not be discoverable by other users.
        </flux:text>

        <flux:field>
            <flux:label>{{ __('Publish Date') }}</flux:label>
            <flux:description>
                {!! __('Select the date and time the addon will be published.') !!}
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
        :report-target="$this->addon"
        name="addon-action-unpublish-{{ $this->addonId }}"
        icon="eye-slash"
        color="amber"
        :heading="__('Unpublish Addon')"
        :subheading="__('Hide from visitors')"
        :confirm-label="__('Unpublish')"
        confirm="$wire.unpublish()"
        :reason="$this->showModerationReason ? 'optional' : null"
    >
        <flux:text class="text-sm text-gray-300">
            Are you sure you want to unpublish the "{{ $this->addonName }}" addon?
        </flux:text>
        <flux:text class="text-sm text-gray-300">
            This will remove the published date and prevent visitors on the site from discovering the addon.
        </flux:text>
    </x-moderation.confirm-modal>

    <x-moderation.confirm-modal
        :link-report="$this->showAttachModerationReason && $this->menuOpen"
        :report-target="$this->addon"
        name="addon-action-attach-{{ $this->addonId }}"
        icon="link"
        color="green"
        :heading="__('Attach Addon')"
        :subheading="__('Restore addon to parent mod')"
        :confirm-label="__('Attach')"
        confirm="$wire.attach()"
        :reason="$this->showAttachModerationReason ? 'required' : null"
    >
        <flux:text class="text-sm text-gray-300">
            Are you sure you want to attach the "{{ $this->addonName }}" addon back to its parent mod?
        </flux:text>
        <flux:text class="text-sm text-gray-300">
            This will restore the addon's association with its parent mod and make it visible in the mod's addon
            list.
        </flux:text>
    </x-moderation.confirm-modal>

    <x-moderation.confirm-modal
        :link-report="$this->showAttachModerationReason && $this->menuOpen"
        :report-target="$this->addon"
        name="addon-action-detach-{{ $this->addonId }}"
        icon="link-slash"
        color="amber"
        :heading="__('Detach Addon')"
        :subheading="__('Remove from parent mod')"
        :confirm-label="__('Detach')"
        confirm="$wire.detach()"
        :reason="$this->showAttachModerationReason ? 'required' : null"
    >
        <flux:text class="text-sm text-gray-300">
            Are you sure you want to detach the "{{ $this->addonName }}" addon from its parent mod?
        </flux:text>

        <div class="rounded-lg border border-amber-700 bg-amber-950/30 p-4">
            <div class="flex items-start gap-3">
                <flux:icon
                    name="exclamation-triangle"
                    class="mt-0.5 h-5 w-5 flex-shrink-0 text-amber-600"
                />
                <div>
                    <flux:text class="text-sm font-medium text-amber-200">
                        {{ __('Important!') }}
                    </flux:text>
                    <flux:text class="mt-1 text-sm text-amber-300">
                        Detaching this addon will hide it from the parent mod's addon list. The addon will
                        remain accessible via direct link and search, but will no longer appear as associated
                        with the parent mod.
                    </flux:text>
                </div>
            </div>
        </div>
    </x-moderation.confirm-modal>
</div>
