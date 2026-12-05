<?php

declare(strict_types=1);

namespace App\Enums;

enum CollaboratorMembershipChange: string
{
    case Removed = 'removed';

    case PermissionsChanged = 'permissions_changed';

    public function subject(string $subjectName): string
    {
        return match ($this) {
            self::Removed => __('You were removed from the team of ":subject"', ['subject' => $subjectName]),
            self::PermissionsChanged => __('Your permissions on ":subject" changed', ['subject' => $subjectName]),
        };
    }
}
