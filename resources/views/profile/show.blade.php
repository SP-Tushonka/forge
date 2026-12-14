<x-layouts::base>
    <x-slot:title>
        {{ __('Edit your profile information') }}
    </x-slot>

    <x-slot:description>
        {{ __('Edit your profile information and password.') }}
    </x-slot>

    <x-slot:header>
        <h2 class="text-xl font-semibold leading-tight text-gray-100">
            {{ __('Profile') }}
        </h2>
    </x-slot>

    <div>
        <div class="max-w-page mx-auto py-6 sm:px-6 sm:pt-0 lg:px-8">
            @if (Laravel\Fortify\Features::canUpdateProfileInformation())
                @livewire('profile.update-profile-form')

                <x-section-border />
            @endif

            @if (Laravel\Fortify\Features::enabled(Laravel\Fortify\Features::updatePasswords()))
                <div class="mt-10 sm:mt-0">
                    @livewire('profile.update-password-form')
                </div>

                <x-section-border />
            @endif

            @if (Laravel\Fortify\Features::canManageTwoFactorAuthentication())
                <div class="mt-10 sm:mt-0">
                    @livewire('profile.two-factor-authentication-form')
                </div>

                <x-section-border />
            @endif

            {{-- OAuth Management --}}
            <div
                id="connected-accounts"
                class="mt-10 sm:mt-0"
            >
                @livewire('profile.manage-oauth-connections')
            </div>
            <x-section-border />

            {{-- Notification Preferences --}}
            <div class="mt-10 sm:mt-0">
                @livewire('profile.notification-preferences')
            </div>
            <x-section-border />

            {{-- Blocked Users Management --}}
            <div class="mt-10 sm:mt-0">
                @livewire('blocked-users')
            </div>
            <x-section-border />

            <div class="mt-10 sm:mt-0">
                @livewire('ignored-mods')
            </div>
            <x-section-border />

            <div class="mt-10 sm:mt-0">
                @livewire('ignored-users')
            </div>
            <x-section-border />

            <div
                id="devices"
                class="mt-10 sm:mt-0"
            >
                @livewire('profile.devices')
            </div>

            <x-section-border />

            <div class="mt-10 sm:mt-0">
                @livewire('profile.delete-user-form')
            </div>
        </div>
    </div>
</x-layouts::base>
