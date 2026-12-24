<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Represents what triggered a file verification.
 */
enum VerificationTrigger: string
{
    /**
     * Triggered by the scheduled verification sweep when a version's download file has changed.
     */
    case ChangeDetected = 'change_detected';

    /**
     * Triggered manually by an administrator.
     */
    case Manual = 'manual';

    /**
     * Triggered when a new mod or addon version is created.
     */
    case Upload = 'upload';

    /**
     * Triggered when a version's download link is changed.
     */
    case LinkUpdated = 'link_updated';

    /**
     * Triggered when the latest completed verification ran under an older checks version than the current one.
     */
    case ChecksUpdated = 'checks_updated';

    /**
     * Triggered by the scheduled verification sweep when the latest completed verification errored.
     */
    case Retry = 'retry';

    /**
     * Triggered when something a file is checked against has changed: the version number, the mod's GUID, the SPT range or
     * the VirusTotal links.
     */
    case DetailsUpdated = 'details_updated';

    /**
     * The checks the Forge starts on its own, without a change to the build or its file.
     *
     * @return list<self>
     */
    public static function background(): array
    {
        return [self::ChecksUpdated, self::Retry];
    }

    /**
     * Get a human-readable label for the trigger.
     */
    public function label(): string
    {
        return match ($this) {
            self::ChangeDetected => 'Change Detected',
            self::Manual => 'Manual',
            self::Upload => 'Upload',
            self::LinkUpdated => 'Link Updated',
            self::ChecksUpdated => 'Checks Updated',
            self::Retry => 'Automatic Retry',
            self::DetailsUpdated => 'Details Updated',
        };
    }

    public function isBackground(): bool
    {
        return in_array($this, self::background(), true);
    }
}
