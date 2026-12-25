<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How the stats charts bucket days: one point per UTC day, ISO week (Monday start) or calendar month.
 */
enum StatsGrain: string
{
    case Daily = 'daily';
    case Weekly = 'weekly';
    case Monthly = 'monthly';
}
