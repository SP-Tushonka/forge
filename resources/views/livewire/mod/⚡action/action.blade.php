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
                @cachedCan('viewActions', $this->mod)
                <flux:menu.group heading="Author Actions">
                    @cachedCan('update', $this->mod)
                    <flux:menu.item
                        href="{{ route('mod.edit', $this->modId) }}"
                        icon:trailing="pencil-square"
                    >Edit Mod</flux:menu.item>
                    @endcachedCan
                    @cachedCan('viewStats', $this->mod)
                    <flux:menu.item
                        href="{{ route('mod.stats', ['modId' => $this->modId, 'slug' => $this->mod->slug]) }}"
                        icon:trailing="chart-bar"
                    >View Stats</flux:menu.item>
                    @endcachedCan
                    @cachedCan('viewTeam', [App\Models\Collaborator::class, $this->mod])
                    <flux:menu.item
                        href="{{ route('mod.collaborators', ['modId' => $this->modId, 'slug' => $this->mod->slug]) }}"
                        icon:trailing="user-group"
                    >Collaborators</flux:menu.item>
                    @endcachedCan
                    @cachedCan('create', [App\Models\ModVersion::class, $this->mod])
                    <flux:menu.item
                        href="{{ route('mod.version.create', $this->modId) }}"
                        icon:trailing="arrow-up-tray"
                    >Upload New Version</flux:menu.item>
                    @endcachedCan
                    @if ($this->modPublished)
                        @cachedCan('unpublish', $this->mod)
                        <flux:modal.trigger name="mod-action-unpublish-{{ $this->modId }}">
                            <flux:menu.item
                                x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false"
                                icon:trailing="eye-slash"
                            >Unpublish Mod</flux:menu.item>
                        </flux:modal.trigger>
                        @endcachedCan
                    @else
                        @cachedCan('publish', $this->mod)
                        <flux:modal.trigger name="mod-action-publish-{{ $this->modId }}">
                            <flux:menu.item
                                x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false"
                                icon:trailing="eye"
                            >Publish Mod</flux:menu.item>
                        </flux:modal.trigger>
                    @endif
            @endif
            @cachedCan('delete', $this->mod)
            <flux:modal.trigger name="mod-action-delete-{{ $this->modId }}">
                <flux:menu.item
                    x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false; {{ App\View\Components\Moderation\WarnPicker::RESET_JS }}"
                    icon:trailing="trash"
                    variant="danger"
                >Delete Mod</flux:menu.item>
            </flux:modal.trigger>
            @endcachedCan
            </flux:menu.group>
            @endcachedCan
            @if (auth()->user()?->isModOrAdmin())
                <flux:menu.group heading="{{ auth()->user()->role->name }} Actions">
                    @cachedCan('update', $this->mod)
                    <flux:menu.item
                        href="{{ route('mod.edit', $this->modId) }}"
                        icon:trailing="pencil-square"
                    >Edit Mod</flux:menu.item>
                    @endcachedCan
                    @if (!$this->mod->isCollaborator(auth()->user()))
                        @cachedCan('viewStats', $this->mod)
                        <flux:menu.item
                            href="{{ route('mod.stats', ['modId' => $this->modId, 'slug' => $this->mod->slug]) }}"
                            icon:trailing="chart-bar"
                        >View Stats</flux:menu.item>
                        @endcachedCan
                        @cachedCan('viewTeam', [App\Models\Collaborator::class, $this->mod])
                        <flux:menu.item
                            href="{{ route('mod.collaborators', ['modId' => $this->modId, 'slug' => $this->mod->slug]) }}"
                            icon:trailing="user-group"
                        >Collaborators</flux:menu.item>
                        @endcachedCan
                    @endif
                    @can('viewAny', \App\Models\Report::class)
                        <flux:menu.item
                            href="{{ route('moderation-history', ['type' => 'mod', 'id' => $this->modId]) }}"
                            icon:trailing="clock"
                        >Moderation History</flux:menu.item>
                    @endcan
                    @if ($this->modFeatured)
                        @cachedCan('unfeature', $this->mod)
                        <flux:modal.trigger name="mod-action-unfeature-{{ $this->modId }}">
                            <flux:menu.item
                                x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false"
                                icon:trailing="arrow-trending-down"
                            >Remove Featured</flux:menu.item>
                        </flux:modal.trigger>
                        @endcachedCan
                    @else
                        @cachedCan('feature', $this->mod)
                        <flux:modal.trigger name="mod-action-feature-{{ $this->modId }}">
                            <flux:menu.item
                                x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false"
                                icon:trailing="sparkles"
                            >Feature Mod</flux:menu.item>
                        </flux:modal.trigger>
                        @endcachedCan
                    @endif
                    @if ($this->modDisabled)
                        @cachedCan('enable', $this->mod)
                        <flux:modal.trigger name="mod-action-enable-{{ $this->modId }}">
                            <flux:menu.item
                                x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false"
                                icon:trailing="eye"
                            >Enable Mod</flux:menu.item>
                        </flux:modal.trigger>
                        @endcachedCan
                    @else
                        @cachedCan('disable', $this->mod)
                        <flux:modal.trigger name="mod-action-disable-{{ $this->modId }}">
                            <flux:menu.item
                                x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false; {{ App\View\Components\Moderation\WarnPicker::RESET_JS }}"
                                icon:trailing="eye-slash"
                            >Disable Mod</flux:menu.item>
                        </flux:modal.trigger>
                    @endif
            @endif
            @cachedCan('delete', $this->mod)
                <flux:modal.trigger name="mod-action-delete-{{ $this->modId }}">
                    <flux:menu.item
                        x-on:click="$wire.moderationReportId = null; $wire.moderationResolveReport = false; {{ App\View\Components\Moderation\WarnPicker::RESET_JS }}"
                        icon:trailing="trash"
                        variant="danger"
                    >Delete Mod</flux:menu.item>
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
    {{-- In the homepage featured section, the parent must handle the action so the listing can be updated --}}
    <x-moderation.confirm-modal
        :link-report="$this->showModerationReason && $this->menuOpen"
        :report-target="$this->mod"
        name="mod-action-unfeature-{{ $this->modId }}"
        icon="arrow-trending-down"
        color="amber"
        :heading="__('Unfeature Mod')"
        :subheading="__('Remove from featured section')"
        :confirm-label="__('Remove Featured')"
        :confirm="$homepageFeatured
            ? '$wire.$parent.unfeatureMod(' .
                $this->modId .
                ', $wire.moderationReason, $wire.moderationReportId, $wire.moderationResolveReport); $wire.moderationReportId = null; $wire.moderationResolveReport = false'
            : '$wire.unfeature()'"
        :reason="$this->showModerationReason ? 'optional' : null"
    >
        <flux:text class="text-sm text-gray-300">
            Are you sure you want to unfeature the "{{ $this->modName }}" mod?
        </flux:text>
        <flux:text class="text-sm text-gray-300">
            This will remove the mod from the homepage featured section and remove the "featured" ribbon on its
            listing card.
        </flux:text>
    </x-moderation.confirm-modal>

    <x-moderation.confirm-modal
        :link-report="$this->showModerationReason && $this->menuOpen"
        :report-target="$this->mod"
        name="mod-action-feature-{{ $this->modId }}"
        icon="sparkles"
        color="blue"
        :heading="__('Feature Mod')"
        :subheading="__('Highlight this mod')"
        :confirm-label="__('Feature')"
        confirm="$wire.feature()"
        :reason="$this->showModerationReason ? 'optional' : null"
    >
        <flux:text class="text-sm text-gray-300">
            Are you sure you want to feature the "{{ $this->modName }}" mod?
        </flux:text>
        <flux:text class="text-sm text-gray-300">
            This will add the mod to the homepage featured section and add the "featured" ribbon on its listing
            card.
        </flux:text>
    </x-moderation.confirm-modal>

    <x-moderation.confirm-modal
        :link-report="$this->showModerationReason && $this->menuOpen"
        :report-target="$this->mod"
        :warn="$this->showModerationReason && $this->menuOpen"
        name="mod-action-disable-{{ $this->modId }}"
        icon="eye-slash"
        color="amber"
        :heading="__('Disable Mod')"
        :subheading="__('Hide from visitors')"
        :confirm-label="__('Disable')"
        confirm="$wire.disable()"
        :reason="$this->showModerationReason ? 'required' : null"
        :user-message="$this->showModerationUserMessage"
    >
        <flux:text class="text-sm text-gray-300">
            Are you sure you want to disable the "{{ $this->modName }}" mod?
        </flux:text>
        <flux:text class="text-sm text-gray-300">
            This will prevent visitors on the site from seeing the mod.
        </flux:text>
    </x-moderation.confirm-modal>

    <x-moderation.confirm-modal
        :link-report="$this->showModerationReason && $this->menuOpen"
        :report-target="$this->mod"
        name="mod-action-enable-{{ $this->modId }}"
        icon="eye"
        color="green"
        :heading="__('Enable Mod')"
        :subheading="__('Make visible to visitors')"
        :confirm-label="__('Enable')"
        confirm="$wire.enable()"
        :reason="$this->showModerationReason ? 'required' : null"
        :user-message="$this->showModerationUserMessage"
    >
        <flux:text class="text-sm text-gray-300">
            Are you sure you want to enable the "{{ $this->modName }}" mod?
        </flux:text>
        <flux:text class="text-sm text-gray-300">
            This will allow visitors on the site to see the mod.
        </flux:text>
    </x-moderation.confirm-modal>

    <x-moderation.confirm-modal
        :link-report="$this->showModerationReason && $this->menuOpen"
        :report-target="$this->mod"
        :warn="$this->showModerationReason && $this->menuOpen"
        name="mod-action-delete-{{ $this->modId }}"
        icon="trash"
        color="red"
        :heading="__('Delete Mod')"
        :subheading="__('Permanent deletion')"
        :confirm-label="__('Delete')"
        :confirm="'$wire.$parent.deleteMod(' .
            $this->modId .
            ', \'' .
            $routeName .
            '\', $wire.moderationReason, $wire.moderationUserMessage, $wire.moderationReportId, $wire.moderationResolveReport, $wire.moderationWarn, $wire.moderationWarnUserId); $wire.moderationReportId = null; $wire.moderationResolveReport = false; ' .
            App\View\Components\Moderation\WarnPicker::RESET_JS"
        :reason="$this->showModerationReason ? 'required' : null"
        :user-message="$this->showModerationUserMessage"
        danger-note="This action cannot be undone"
    >
        <flux:text class="text-sm text-gray-300">
            Are you sure you want to delete the "{{ $this->modName }}" mod?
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
                        The mod will be permanently deleted, along with all mod versions, mod comments, and any
                        other data tied directly to the mod. If this isn't necessary, you should simply disable
                        the mod instead.
                    </flux:text>
                </div>
            </div>
        </div>
    </x-moderation.confirm-modal>

    <x-moderation.confirm-modal
        :link-report="$this->showModerationReason && $this->menuOpen"
        :report-target="$this->mod"
        name="mod-action-publish-{{ $this->modId }}"
        icon="eye"
        color="green"
        :heading="__('Publish Mod')"
        :subheading="__('Make visible to visitors')"
        :confirm-label="__('Publish')"
        confirm="$wire.publish()"
        :reason="$this->showModerationReason ? 'optional' : null"
    >
        <flux:text class="text-sm text-gray-300">
            Select the date and time the mod "{{ $this->modName }}" will be published. If the mod is not
            published, it will not be discoverable by other users.
        </flux:text>

        <flux:field>
            <flux:label>{{ __('Publish Date') }}</flux:label>
            <flux:description>
                {!! __('Select the date and time the mod will be published.') !!}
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
        :report-target="$this->mod"
        name="mod-action-unpublish-{{ $this->modId }}"
        icon="eye-slash"
        color="amber"
        :heading="__('Unpublish Mod')"
        :subheading="__('Hide from visitors')"
        :confirm-label="__('Unpublish')"
        confirm="$wire.unpublish()"
        :reason="$this->showModerationReason ? 'optional' : null"
    >
        <flux:text class="text-sm text-gray-300">
            Are you sure you want to unpublish the "{{ $this->modName }}" mod?
        </flux:text>
        <flux:text class="text-sm text-gray-300">
            This will remove the published date and prevent visitors on the site from discovering the mod.
        </flux:text>
    </x-moderation.confirm-modal>
</div>
