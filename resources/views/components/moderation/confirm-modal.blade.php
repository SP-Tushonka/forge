@props([
    'icon',
    'color' => 'amber',
    'heading',
    'subheading',
    'confirmLabel',
    'confirmIcon' => null,
    'confirm' => null,
    'confirmWire' => null,
    'reason' => null,
    'userMessage' => false,
    'dangerNote' => null,
    'confirmTest' => null,
    'cancelTest' => null,
    'linkReport' => false,
    'reportTarget' => null,
    'warn' => false,
])

@php
    // Tailwind only sees literal class strings, so the colour map holds the full classes.
    $classes = [
        'amber' => ['icon' => 'text-amber-600', 'confirm' => 'bg-amber-600 text-white hover:bg-amber-700'],
        'green' => ['icon' => 'text-green-600', 'confirm' => 'bg-green-600 text-white hover:bg-green-700'],
        'blue' => ['icon' => 'text-blue-600', 'confirm' => 'bg-blue-600 text-white hover:bg-blue-700'],
        'red' => ['icon' => 'text-red-600', 'confirm' => 'bg-red-600 text-white hover:bg-red-700'],
    ][$color];

    $name = $attributes->get('name');
    $flag = $attributes->wire('model')->value();

    $reset = "\$wire.moderationReason = ''; \$wire.moderationUserMessage = ''; ";
    if ($linkReport) {
        $reset .= "\$wire.moderationReportId = null; \$wire.moderationResolveReport = false; ";
    }
    $withWarn = $linkReport && $warn;
    if ($withWarn) {
        $reset .= App\View\Components\Moderation\WarnPicker::RESET_JS . '; ';
    }
    $cancelClick = $name ? $reset . "\$flux.modal('{$name}').close()" : "\$wire.{$flag} = false; " . rtrim($reset);

    $confirmClick = $confirm !== null ? ($name ? "\$flux.modal('{$name}').close(); " : '') . $confirm : null;

    $guards = array_filter([
        $reason === 'required' ? '!$wire.moderationReason.trim()' : null,
        $userMessage ? '!$wire.moderationUserMessage.trim()' : null,
    ]);
    if ($linkReport) {
        $guards[] = '$wire.moderationReportId && $wire.moderationResolveReport && !$wire.moderationReason.trim()';
    }
    if ($withWarn) {
        $guards[] = '$wire.moderationWarn && !$wire.moderationWarnUserId';
    }
    $disabled = $guards ? implode(' || ', array_map(fn($guard) => "({$guard})", $guards)) : null;

    $cancelAttributes = new \Illuminate\View\ComponentAttributeBag(
        array_filter([
            'x-on:click' => $cancelClick,
            'data-test' => $cancelTest,
        ]),
    );
    $confirmAttributes = new \Illuminate\View\ComponentAttributeBag(
        array_filter([
            'x-on:click' => $confirmClick,
            'wire:click' => $confirmWire,
            'x-bind:disabled' => $disabled,
            'data-test' => $confirmTest,
        ]),
    );
@endphp

<flux:modal {{ $attributes->class('md:w-[500px] lg:w-[600px]') }}>
    <div class="space-y-0">
        <div class="mb-6 border-b border-gray-700 pb-6">
            <div class="flex items-center gap-3">
                <flux:icon
                    :name="$icon"
                    class="{{ $classes['icon'] }} h-8 w-8"
                />
                <div>
                    <flux:heading
                        size="xl"
                        class="text-gray-100"
                    >
                        {{ $heading }}
                    </flux:heading>
                    <flux:text class="mt-1 text-sm text-gray-400">
                        {{ $subheading }}
                    </flux:text>
                </div>
            </div>
        </div>

        <div class="space-y-4">
            {{ $slot }}

            @if ($reason)
                <flux:textarea
                    wire:model="moderationReason"
                    :label="$reason === 'required' ? __('Reason') : __('Reason (optional)')"
                    :badge="$reason === 'required' ? 'Required' : null"
                    placeholder="{{ __('Enter reason for this action...') }}"
                    rows="3"
                />
            @endif
            @if ($userMessage)
                <x-moderation.user-message-field model="moderationUserMessage" />
            @endif
            @if ($linkReport)
                <x-moderation.report-picker :target="$reportTarget" />
            @endif
            @if ($withWarn)
                <x-moderation.warn-picker :subject="$reportTarget" />
            @endif
        </div>

        @if ($dangerNote !== null)
            <div class="mt-6 flex items-center justify-between border-t border-gray-700 pt-6">
                <div class="flex items-center text-xs text-red-400">
                    <flux:icon
                        name="shield-exclamation"
                        class="mr-2 h-4 w-4 flex-shrink-0"
                    />
                    <span class="leading-tight">
                        {{ __($dangerNote) }}
                    </span>
                </div>

                <div class="flex gap-3">
                    <flux:button
                        :attributes="$cancelAttributes"
                        variant="outline"
                        size="sm"
                    >
                        {{ __('Cancel') }}
                    </flux:button>
                    <flux:button
                        :attributes="$confirmAttributes"
                        variant="primary"
                        size="sm"
                        :icon="$confirmIcon ?? $icon"
                        class="{{ $classes['confirm'] }}"
                    >
                        {{ $confirmLabel }}
                    </flux:button>
                </div>
            </div>
        @else
            <div class="mt-6 flex items-center justify-end gap-3 border-t border-gray-700 pt-6">
                <flux:button
                    :attributes="$cancelAttributes"
                    variant="outline"
                    size="sm"
                >
                    {{ __('Cancel') }}
                </flux:button>
                <flux:button
                    :attributes="$confirmAttributes"
                    variant="primary"
                    size="sm"
                    :icon="$confirmIcon ?? $icon"
                    class="{{ $classes['confirm'] }}"
                >
                    {{ $confirmLabel }}
                </flux:button>
            </div>
        @endif
    </div>
</flux:modal>
