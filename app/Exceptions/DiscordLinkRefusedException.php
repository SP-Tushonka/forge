<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Linking a Discord account was refused. The message is shown verbatim to the member.
 */
final class DiscordLinkRefusedException extends RuntimeException
{
    public static function because(string $message): self
    {
        return new self($message);
    }
}
