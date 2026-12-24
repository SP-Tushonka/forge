<?php

declare(strict_types=1);

namespace App\Traits\Livewire;

use App\Models\AddonVersion;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;

trait RefusesWhileChecked
{
    protected function refuseWhileChecked(ModVersionBuild|ModVersion|AddonVersion $target): bool
    {
        $locked = $target->isLockedFor(Auth::user());

        if ($locked) {
            Flux::toast(text: __('Being checked, try again in a moment.'), variant: 'warning');
        }

        return $locked;
    }
}
