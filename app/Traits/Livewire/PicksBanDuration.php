<?php

declare(strict_types=1);

namespace App\Traits\Livewire;

use App\Actions\Staff\BanUser;
use App\Actions\Staff\ChangeBan;
use Illuminate\Validation\Rule;

trait PicksBanDuration
{
    public string $banDuration = '';

    /** A string, because an int property would silently turn "1.5" into 1. */
    public string $customBanAmount = '';

    public string $customBanUnit = 'hours';

    /**
     * @return array<string, list<mixed>>
     */
    protected function banDurationRules(bool $canKeep = false): array
    {
        $choices = [...array_keys(BanUser::DURATIONS), 'custom', ...($canKeep ? [ChangeBan::KEEP] : [])];

        return [
            'banDuration' => ['required', Rule::in($choices)],
            'customBanAmount' => ['exclude_unless:banDuration,custom', 'required', 'integer', $this->customBanUnit === 'days' ? 'between:1,60' : 'between:1,1440'],
            'customBanUnit' => ['exclude_unless:banDuration,custom', 'required', 'in:hours,days'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return ['customBanAmount' => __('Enter a whole number, from 1 to 1440 hours or 1 to 60 days.')];
    }

    protected function chosenBanDuration(): string
    {
        return $this->banDuration === 'custom' ? $this->customBanAmount.'_'.$this->customBanUnit : $this->banDuration;
    }

    protected function resetBanDuration(): void
    {
        $fields = ['banDuration', 'customBanAmount', 'customBanUnit'];

        $this->reset($fields);
        $this->resetErrorBag($fields);
    }
}
