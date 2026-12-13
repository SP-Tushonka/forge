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
}
