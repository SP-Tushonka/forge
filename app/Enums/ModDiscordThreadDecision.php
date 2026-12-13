<?php

declare(strict_types=1);

namespace App\Enums;

enum ModDiscordThreadDecision: string
{
    case Approve = 'approve';
    case Deny = 'deny';
    case Revoke = 'revoke';
}
