@php
    use App\Models\UserWarning;

    $activeWarnings = $ban?->metas['changed'] ?? false ? null : $ban?->metas['active_warnings'] ?? null;
    $banLength = $activeWarnings
        ? UserWarning::banLength(UserWarning::banDurationFor((int) $activeWarnings) ?? 'permanent')
        : null;
@endphp

<x-layouts::base title="Account banned - {{ config('app.name') }}">
    <div class="flex min-h-[60vh] items-center justify-center px-4">
        <div class="w-full max-w-2xl">
            <div class="rounded-lg bg-gray-900 p-8 shadow-lg md:p-12">
                <div class="text-center">
                    <div class="mb-6 inline-flex h-16 w-16 items-center justify-center rounded-full bg-red-900/20">
                        <svg
                            class="h-8 w-8 text-red-400"
                            fill="none"
                            stroke="currentColor"
                            viewBox="0 0 24 24"
                        >
                            <path
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                stroke-width="2"
                                d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"
                            ></path>
                        </svg>
                    </div>

                    <h1 class="mb-4 text-3xl font-bold text-white md:text-4xl">Your account is banned</h1>

                    @if ($ban)
                        @if ($activeWarnings)
                            <p class="mb-4 text-lg text-gray-400">
                                You reached {{ $activeWarnings }} active warnings, which means a {{ $banLength }}
                                ban.
                            </p>

                            @if ($ban->comment)
                                <div class="mb-4 rounded-lg border border-gray-700 p-4 text-left">
                                    <p class="mb-1 text-sm font-semibold text-gray-300">Latest warning</p>
                                    <p class="whitespace-pre-line text-gray-400">{{ $ban->comment }}</p>
                                </div>
                            @endif
                        @elseif ($ban->comment)
                            <p class="mb-4 text-lg text-gray-400">
                                <span class="font-semibold text-gray-300">Reason:</span>
                                {{ $ban->comment }}
                            </p>
                        @endif

                        <p class="mb-4 text-gray-300">
                            @if ($ban->expired_at)
                                Ban ends: {{ $ban->expired_at->format('F j, Y \a\t g:i A T') }}
                            @else
                                This ban is permanent.
                            @endif
                        </p>

                        @if ($activeWarnings)
                            <p class="text-sm text-gray-500">
                                2 warnings: 7 days, 3 warnings: 30 days, 4 warnings: permanent
                            </p>
                            <p class="mb-4 text-sm text-gray-500">
                                Warnings expire 2 years after they were issued.
                            </p>
                        @endif
                    @endif

                    <p class="text-sm text-gray-400">
                        To appeal, email clodan-spt@hotmail.com or contact us on Discord.
                    </p>

                    {{-- Livewire can show this page in an iframe, so the form targets the whole window. --}}
                    <form
                        method="POST"
                        action="{{ route('logout') }}"
                        target="_top"
                        class="mt-8 border-t border-gray-700 pt-6"
                    >
                        @csrf
                        <p class="mb-4 text-sm text-gray-400">
                            To keep using the site without your account, log out.
                        </p>
                        <flux:button
                            type="submit"
                            variant="primary"
                            icon="arrow-right-start-on-rectangle"
                        >
                            Log Out
                        </flux:button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</x-layouts::base>
