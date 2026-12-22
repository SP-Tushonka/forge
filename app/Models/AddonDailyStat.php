<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\AddonDailyStatFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * One addon's download and page-view totals for one UTC day.
 *
 * @property int $id
 * @property int $addon_id
 * @property string $date UTC day, Y-m-d
 * @property int $downloads
 * @property int $views
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
final class AddonDailyStat extends Model
{
    /** @use HasFactory<AddonDailyStatFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'downloads' => 'integer',
            'views' => 'integer',
        ];
    }
}
