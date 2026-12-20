<div x-effect="$wire.moderationReportId || ($wire.moderationReportId = null, $wire.moderationResolveReport = false)">
    <flux:select
        variant="combobox"
        clearable
        wire:model="moderationReportId"
        :label="__('Related report (optional)')"
        :placeholder="__('Search pending reports...')"
    >
        @foreach ($reports() as $report)
            <flux:select.option
                wire:key="report-option-{{ $report->id }}"
                :value="$report->id"
            >
                {{ $report->pickerLabel() }}
            </flux:select.option>
        @endforeach

        <x-slot name="empty">
            <flux:select.option.empty>
                {{ __('No pending reports') }}
            </flux:select.option.empty>
        </x-slot>
    </flux:select>

    <div
        x-show="$wire.moderationReportId"
        class="pt-3"
    >
        <flux:checkbox
            wire:model="moderationResolveReport"
            :label="__('Resolve report')"
        />
    </div>
</div>
