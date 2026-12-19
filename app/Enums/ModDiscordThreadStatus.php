<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The lifecycle state of a mod's request to show a Discord thread.
 */
enum ModDiscordThreadStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Denied = 'denied';
    case Revoked = 'revoked';
    case Withdrawn = 'withdrawn';
    case Removed = 'removed';

    /**
     * Get the Flux badge colour for the status.
     */
    public function badgeColor(): string
    {
        return match ($this) {
            self::Approved => 'green',
            self::Denied, self::Revoked => 'red',
            default => 'zinc',
        };
    }
}
