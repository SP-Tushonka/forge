<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a visitor gets to see of a mod's Discord thread panel.
 */
enum DiscordPanelAccess: string
{
    case Hidden = 'hidden';
    case Unavailable = 'unavailable';
    case Guest = 'guest';
    case NotLinked = 'not_linked';
    case NotViewer = 'not_viewer';
    case Viewer = 'viewer';
}
