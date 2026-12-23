<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Rules\NotBannedEmail;
use Exception;

final class BannedEmailException extends Exception
{
    public function __construct()
    {
        parent::__construct(NotBannedEmail::MESSAGE);
    }
}
