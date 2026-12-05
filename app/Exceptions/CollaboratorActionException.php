<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * A team rule refused a collaborator action. The message is shown verbatim to the user.
 */
final class CollaboratorActionException extends RuntimeException
{
    public static function because(string $message): self
    {
        return new self($message);
    }
}
