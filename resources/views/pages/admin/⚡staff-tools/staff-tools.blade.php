<div>
    <x-slot name="header">
        <div class="flex w-full items-center justify-between">
            <div>
                <h2 class="text-xl font-semibold leading-tight text-gray-200">
                    {{ __('Staff Tools') }}
                </h2>
            </div>
        </div>
    </x-slot>

    <div
        x-data="{ selectedTab: window.location.hash ? window.location.hash.substring(1) : 'users' }"
        x-init="$watch('selectedTab', (tab) => { window.location.hash = tab })"
        class="max-w-page mx-auto flex flex-col gap-4 px-6 py-6 sm:pt-0 lg:px-8"
    >
        <div>
            {{-- Mobile --}}
            <div class="sm:hidden">
                <flux:select
                    variant="listbox"
                    x-model="selectedTab"
                    label:sr-only="{{ __('Select a tool') }}"
                >
                    <flux:select.option value="users">{{ __('Users') }}</flux:select.option>
                    <flux:select.option value="mods">{{ __('Mods') }}</flux:select.option>
                    <flux:select.option value="reactions">{{ __('Reactions') }}</flux:select.option>
                </flux:select>
            </div>

            {{-- Desktop --}}
            <div class="hidden sm:block">
                <nav
                    class="flex gap-1 rounded-xl bg-gray-950 p-1 shadow-md shadow-gray-950"
                    aria-label="{{ __('Staff tools') }}"
                >
                    <x-tab-button
                        name="Users"
                        value="users"
                    />
                    <x-tab-button
                        name="Mods"
                        value="mods"
                    />
                    <x-tab-button
                        name="Reactions"
                        value="reactions"
                    />
                </nav>
            </div>
        </div>

        <div x-show="selectedTab === 'users'">
            <livewire:admin.staff-tools.user-tool />
        </div>

        <div x-show="selectedTab === 'mods'">
            <livewire:admin.staff-tools.mod-tool />
        </div>

        <div x-show="selectedTab === 'reactions'">
            <livewire:admin.staff-tools.emoji-tool />
        </div>
    </div>
</div>
