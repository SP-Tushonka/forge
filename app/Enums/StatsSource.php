<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * A source feeding the stats pages. The value doubles as the daily stats column the source writes.
 */
enum StatsSource: string
{
    case Downloads = 'downloads';
    case Views = 'views';
}
