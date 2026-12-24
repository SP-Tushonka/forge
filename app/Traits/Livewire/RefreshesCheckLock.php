<?php

declare(strict_types=1);

namespace App\Traits\Livewire;

use Livewire\Attributes\On;

/**
 * For action menus with items that lock while a check runs. Use it next to ModerationActionMenu.
 */
trait RefreshesCheckLock
{
    /**
     * A menu that was never opened has nothing to redraw.
     */
    #[On('mod-builds-updated')]
    public function refreshLock(): void
    {
        if (! $this->menuOpen) {
            $this->skipRender();
        }
    }
}
