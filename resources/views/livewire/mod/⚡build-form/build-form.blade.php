<div>
    <flux:modal
        name="mod-build-form"
        wire:model.self="showBuildForm"
        class="md:w-[640px]"
    >
        @if ($this->version)
            <form
                wire:submit="save"
                class="space-y-6"
            >
                <div>
                    <flux:heading size="lg">
                        {{ $buildId === null ? __('Add Build to :version', ['version' => $this->version->version]) : __('Edit Build') }}
                    </flux:heading>
                    <flux:text class="mt-2">
                        {{ __('Each build is one download for its own SPT range. Two builds of :version can\'t cover the same SPT version.', ['version' => $this->version->version]) }}
                    </flux:text>
                </div>

                <flux:field>
                    <flux:label>{{ __('Download Link') }}</flux:label>
                    <flux:description>
                        {{ __('Provide a direct download link to the mod file. The mod archive must follow the structure specified in the file submission guidelines or the launcher will not support automatic installs or updates for your mod.') }}
                    </flux:description>
                    <flux:input
                        type="url"
                        wire:model.blur="link"
                        placeholder="https://www.example.com/your-mod-archive.7zip"
                    />
                    <flux:error name="link" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('SPT Version Constraint') }}</flux:label>
                    <flux:description>
                        {{ __('Specify which SPT versions this build is compatible with using semantic version constraints. For example, you can use the value ~3.11.0 to match all 3.11 versions. Works just like Composer or NPM. Start typing to see matches below.') }}
                    </flux:description>
                    <flux:input
                        type="text"
                        wire:model.live.debounce="sptVersionConstraint"
                        placeholder="~3.11.0"
                    />
                    <flux:error name="sptVersionConstraint" />
                    @if (count($matchingSptVersions) > 0)
                        <div class="mt-2 space-y-1">
                            <p class="text-sm text-gray-400">{{ __('Current Matching SPT Versions:') }}</p>
                            <div class="flex flex-wrap gap-2">
                                @foreach ($matchingSptVersions as $matchingSptVersion)
                                    <span
                                        class="badge-version {{ $matchingSptVersion['color_class'] }} inline-flex items-center text-nowrap rounded-md px-2 py-1 text-xs font-medium"
                                    >
                                        {{ $matchingSptVersion['version'] }}
                                    </span>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </flux:field>

                @if ($this->modGuidRequired && empty($modGuid))
                    <flux:callout
                        icon="information-circle"
                        color="amber"
                    >
                        <flux:callout.text>
                            <div class="space-y-3">
                                <div>
                                    <strong>{{ __('Mod GUID Required') }}</strong>
                                    <p class="mt-1 text-sm">
                                        {{ __('This build targets SPT 4.0.0 or above, which requires a mod GUID. Enter a unique identifier for your mod in reverse domain notation, using only lowercase letters, numbers, hyphens, and dots. This GUID will be saved to the mod and should correspond to the one in your mod files, though casing is ignored.') }}
                                        {!! __(
                                            'Please see the <a href=":url" target="_blank" class="underline hover:no-underline">Content Guidelines</a> for more information.',
                                            ['url' => route('static.content-guidelines') . '#mod-types-requirements'],
                                        ) !!}
                                    </p>
                                </div>
                                @if ($this->canEditMod)
                                    <div
                                        class="flex items-start gap-3"
                                        x-data="{ count: 0, text: '' }"
                                    >
                                        <div class="flex-1">
                                            <flux:input
                                                type="text"
                                                wire:model.live="newModGuid"
                                                maxlength="255"
                                                x-model="text"
                                                @input="text = $normalizeGuid($el); count = text.length"
                                                placeholder="com.username.modname"
                                            />
                                            <div
                                                class="mt-1 text-xs text-gray-400"
                                                x-text="`Max Length: ${count}/255`"
                                            ></div>
                                        </div>
                                        <flux:button
                                            variant="primary"
                                            size="sm"
                                            wire:click="saveGuid"
                                            wire:loading.attr="disabled"
                                            type="button"
                                            class="mt-1"
                                        >
                                            <span
                                                wire:loading.remove
                                                wire:target="saveGuid"
                                            >{{ __('Save GUID') }}</span>
                                            <span
                                                wire:loading
                                                wire:target="saveGuid"
                                            >{{ __('Saving...') }}</span>
                                        </flux:button>
                                    </div>
                                @else
                                    <p
                                        class="text-sm font-medium"
                                        data-test="guid-needs-edit-details"
                                    >{{ __('Ask a teammate with Edit details to set the GUID.') }}</p>
                                @endif
                                <flux:error name="newModGuid" />
                            </div>
                        </flux:callout.text>
                    </flux:callout>
                @endif

                <flux:field>
                    <flux:label>{{ __('VirusTotal Links') }}</flux:label>
                    <flux:description>{!! __(
                        'Provide links to the <a href="https://www.virustotal.com" target="_blank" class="underline text-white hover:text-cyan-200 transition-colors">VirusTotal</a> scan results for this build\'s files. This helps users verify the safety of your mod. At least one link is required.',
                    ) !!}</flux:description>

                    <div class="space-y-3">
                        @foreach ($virusTotalLinks as $index => $virusTotalLink)
                            <div class="flex items-center gap-2">
                                <div class="flex-1">
                                    <flux:input
                                        type="url"
                                        wire:model.blur="virusTotalLinks.{{ $index }}.url"
                                        placeholder="https://www.virustotal.com/..."
                                    />
                                </div>
                                <div class="w-40">
                                    <flux:input
                                        type="text"
                                        wire:model.blur="virusTotalLinks.{{ $index }}.label"
                                        placeholder="Label (optional)"
                                    />
                                </div>
                                @if ($index > 0)
                                    <flux:button
                                        variant="ghost"
                                        size="sm"
                                        wire:click="removeVirusTotalLink({{ $index }})"
                                        type="button"
                                        icon="x-mark"
                                    />
                                @endif
                            </div>
                            @error('virusTotalLinks.' . $index . '.url')
                                <flux:error>{{ $message }}</flux:error>
                            @enderror
                        @endforeach

                        <flux:button
                            variant="ghost"
                            size="sm"
                            wire:click="addVirusTotalLink"
                            type="button"
                            icon="plus"
                        >
                            {{ __('Add Link') }}
                        </flux:button>
                    </div>

                    <flux:error name="virusTotalLinks" />
                </flux:field>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button
                        type="submit"
                        variant="primary"
                        data-test="build-form-submit"
                    >{{ $buildId === null ? __('Add Build') : __('Save Build') }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
