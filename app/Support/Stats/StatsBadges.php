<?php

declare(strict_types=1);

namespace App\Support\Stats;

use App\Models\Addon;
use App\Models\Mod;

/**
 * The state labels shown beside a mod or addon in a stats list.
 */
final class StatsBadges
{
    /**
     * @return list<string>
     */
    public function for(Mod|Addon $model): array
    {
        $badges = [];

        if ($model->disabled) {
            $badges[] = 'Disabled';
        } elseif ($model->published_at === null || $model->published_at->isFuture()) {
            $badges[] = 'Unpublished';
        }

        if ($model instanceof Addon && $model->isDetached()) {
            $badges[] = 'Detached';
        }

        return $badges;
    }
}
