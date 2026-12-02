<?php

declare(strict_types=1);

namespace App\Enums;

enum ModSortOrder: string
{
    case Created = 'created';

    case Updated = 'updated';

    case Downloaded = 'downloaded';

    case Favourited = 'favourited';

    case Endorsed = 'endorsed';

    public function label(): string
    {
        return match ($this) {
            self::Created => __('Newest'),
            self::Updated => __('Recently Updated'),
            self::Downloaded => __('Most Downloaded'),
            self::Favourited => __('Most Favourited'),
            self::Endorsed => __('Most Endorsed'),
        };
    }
}
