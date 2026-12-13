<?php

declare(strict_types=1);

namespace App\Actions\DiscordThreads;

use App\Enums\ModDiscordThreadStatus;
use App\Models\Mod;
use App\Models\ModDiscordThread;

/**
 * Ends a mod's thread when its owner changes: the new owner didn't ask for it.
 */
final class EndModDiscordThreads
{
    public function execute(Mod $mod): void
    {
        ModDiscordThread::query()
            ->where('mod_id', $mod->id)
            ->whereIn('status', [ModDiscordThreadStatus::Pending, ModDiscordThreadStatus::Approved])
            ->update(['status' => ModDiscordThreadStatus::Removed]);
    }
}
