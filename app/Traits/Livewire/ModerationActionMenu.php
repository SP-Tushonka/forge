<?php

declare(strict_types=1);

namespace App\Traits\Livewire;

use Illuminate\Support\Facades\Cache;

/** @phpstan-ignore trait.unused */
trait ModerationActionMenu
{
    /**
     * Whether the action menu is currently open.
     */
    public bool $menuOpen = false;

    /**
     * Load the action menu and compute permissions if needed.
     */
    public function loadMenu(): void
    {
        $this->menuOpen = true;
    }

    /**
     * Staff acting on content they don't own must say why; owners never see the field.
     */
    protected function validateModerationReason(): void
    {
        if ($this->showModerationReason) {
            $this->validate(['moderationReason' => 'required|string|max:1000']);
        }
    }

    /**
     * Staff acting on someone else's content also write its authors a message, when it has any.
     */
    protected function validateModerationUserMessage(): void
    {
        if ($this->showModerationUserMessage) {
            $this->validate(['moderationUserMessage' => 'required|string|max:1000']);
        }
    }

    /**
     * Clear cached permissions for the current model.
     */
    protected function clearPermissionCache(string $cacheKey): void
    {
        Cache::forget($cacheKey);
    }
}
