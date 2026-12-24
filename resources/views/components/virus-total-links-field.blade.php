@props(['links', 'locked' => false, 'disabled' => false])

<flux:field {{ $attributes }}>
    <flux:label>{{ __('VirusTotal Links') }}</flux:label>
    <flux:description>
        @if ($locked)
            {{ __('Being checked, try again in a moment.') }}
        @else
            {!! __(
                'Link the <a href="https://www.virustotal.com" target="_blank" class="underline text-white hover:text-cyan-200 transition-colors">VirusTotal</a> scan of the exact archive behind your download link, or one scan for every DLL and EXE inside it. For SPT 4.0 and newer, the Forge compares them with your file before it goes public.',
            ) !!}
        @endif
    </flux:description>

    <div class="space-y-3">
        @foreach ($links as $index => $link)
            <div>
                <div class="flex items-center gap-2">
                    <div class="flex-1">
                        <flux:input
                            type="url"
                            wire:model.blur="virusTotalLinks.{{ $index }}.url"
                            :disabled="$disabled"
                            placeholder="https://www.virustotal.com/gui/file/..."
                        />
                    </div>
                    <div class="w-40">
                        <flux:input
                            type="text"
                            wire:model.blur="virusTotalLinks.{{ $index }}.label"
                            :disabled="$disabled"
                            placeholder="Label (optional)"
                        />
                    </div>
                    @if ($index > 0)
                        <flux:button
                            variant="ghost"
                            size="sm"
                            wire:click="removeVirusTotalLink({{ $index }})"
                            :disabled="$disabled"
                            type="button"
                            icon="x-mark"
                        />
                    @endif
                </div>
                <flux:error name="virusTotalLinks.{{ $index }}.url" />
                <flux:error name="virusTotalLinks.{{ $index }}.label" />
            </div>
        @endforeach

        <flux:button
            variant="ghost"
            size="sm"
            wire:click="addVirusTotalLink"
            :disabled="$disabled"
            type="button"
            icon="plus"
        >
            {{ __('Add Link') }}
        </flux:button>
    </div>

    <flux:error
        name="virusTotalLinks"
        :deep="false"
    />
</flux:field>
