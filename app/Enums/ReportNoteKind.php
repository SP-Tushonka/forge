<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * RESOLVED and DISMISSED share ReportStatus's values, so a closing status maps straight to its entry kind.
 */
enum ReportNoteKind: string
{
    case UPDATE = 'update';

    case RESOLVED = 'resolved';

    case DISMISSED = 'dismissed';

    case REOPENED = 'reopened';

    public function icon(): string
    {
        return match ($this) {
            self::UPDATE => 'pencil-square',
            self::RESOLVED => 'check-circle',
            self::DISMISSED => 'x-circle',
            self::REOPENED => 'arrow-path',
        };
    }

    public function iconColor(): string
    {
        return match ($this) {
            self::UPDATE => 'text-blue-500',
            self::RESOLVED => 'text-green-500',
            self::DISMISSED => 'text-gray-400',
            self::REOPENED => 'text-amber-500',
        };
    }

    /**
     * The timeline heading for an entry by the given author.
     */
    public function heading(string $author): string
    {
        return match ($this) {
            self::UPDATE => $author,
            self::RESOLVED => 'Resolved by '.$author,
            self::DISMISSED => 'Dismissed by '.$author,
            self::REOPENED => 'Reopened by '.$author,
        };
    }

    public function closesReport(): bool
    {
        return $this === self::RESOLVED || $this === self::DISMISSED;
    }
}
