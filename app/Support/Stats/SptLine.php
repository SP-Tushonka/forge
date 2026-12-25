<?php

declare(strict_types=1);

namespace App\Support\Stats;

/**
 * An SPT line is a major and minor version, such as 4.1, stored as major * 1000 + minor.
 */
final class SptLine
{
    public const int LEGACY = 0;

    private const string LEGACY_SLUG = 'legacy';

    public static function encode(int $major, int $minor): int
    {
        return $major * 1000 + $minor;
    }

    public static function label(int $line): string
    {
        return $line === self::LEGACY ? 'Legacy' : 'SPT '.self::slug($line);
    }

    public static function slug(int $line): string
    {
        return $line === self::LEGACY ? self::LEGACY_SLUG : intdiv($line, 1000).'.'.($line % 1000);
    }

    public static function parse(string $slug): ?int
    {
        if ($slug === self::LEGACY_SLUG) {
            return self::LEGACY;
        }

        if (preg_match('/^(\d{1,3})\.(\d{1,3})$/', $slug, $matches) !== 1) {
            return null;
        }

        $line = self::encode((int) $matches[1], (int) $matches[2]);

        // Only the canonical spelling counts, so 04.1 and 0.0 are not lines.
        return self::slug($line) === $slug ? $line : null;
    }
}
