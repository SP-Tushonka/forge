<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * A figure kept per day for the whole site. The value doubles as the site_daily_stats column.
 */
enum SiteStatsFigure: string
{
    case NewItems = 'new_items';
    case Updates = 'updates';
    case Downloads = 'downloads';
    case Views = 'views';
    case Bytes = 'bytes';
    case FilesWithoutSize = 'files_without_size';
}
