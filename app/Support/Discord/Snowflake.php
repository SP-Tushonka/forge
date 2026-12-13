<?php

declare(strict_types=1);

namespace App\Support\Discord;

final class Snowflake
{
    /**
     * Parse an incoming Discord ID. Only strings are accepted, because clients must send IDs as strings
     * to survive JavaScript's 2^53 integer limit.
     */
    public static function parse(mixed $value): ?int
    {
        if (! is_string($value) || preg_match('/^[1-9][0-9]{16,18}$/', $value) !== 1) {
            return null;
        }

        $int = (int) $value;

        return (string) $int === $value ? $int : null;
    }
}
