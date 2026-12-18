@php
    $invitation = $this->invitation;
    $permissions = $this->permissions;
    $subject = $permissions === [] ? null : $invitation?->authorable;
    $groups = collect($permissions)->groupBy(fn($permission) => $permission->group());
@endphp

<x-slot:title>
    {{ __('Team invitation - The Forge') }}
</x-slot>

<x-slot:description>
    {{ __('Accept or decline an invitation to join a team on The Forge.') }}
</x-slot>

<x-slot:header>
    <h2 class="text-xl font-semibold leading-tight text-gray-100">{{ __('Team invitation') }}</h2>
</x-slot>

<div class="mx-auto max-w-2xl px-4 pt-6 sm:px-6 sm:pt-0 lg:px-8">
    <section class="space-y-6 rounded-lg bg-gray-900 p-6 shadow-xl">
        @if ($subject)
            <div class="space-y-1">
                <flux:heading size="lg">
                    {{ __('Join :name', ['name' => $subject->name]) }}
                </flux:heading>
                <flux:text>
                    {{ __('Invited by :name', ['name' => $invitation->invitedBy?->name]) }}
                    <flux:link
                        :href="$subject->detail_url"
                        class="ml-2"
                    >{{ __('View :name', ['name' => $subject->name]) }}</flux:link>
                </flux:text>
            </div>

            <div class="space-y-4">
                <flux:text>{{ __('You would be able to:') }}</flux:text>
                @foreach ($groups as $group => $groupPermissions)
                    <div data-test="invitation-group">
                        <flux:heading size="sm">{{ __($group) }}</flux:heading>
                        <ul class="mt-1 list-disc space-y-1 ps-5 text-gray-300">
                            @foreach ($groupPermissions as $permission)
                                <li>{{ $permission->label() }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </div>

            <div class="flex flex-wrap gap-3">
                <flux:button
                    variant="primary"
                    wire:click="accept"
                    data-test="accept-invitation"
                >{{ __('Accept') }}</flux:button>
                <flux:button
                    wire:click="decline"
                    data-test="decline-invitation"
                >{{ __('Decline') }}</flux:button>
            </div>
        @else
            <div
                class="space-y-1"
                data-test="invitation-unavailable"
            >
                <flux:heading size="lg">{{ __('This invite is no longer available') }}</flux:heading>
                <flux:text>{{ __('It may have been cancelled, answered, or changed since it was sent.') }}</flux:text>
            </div>
        @endif
    </section>
</div>
