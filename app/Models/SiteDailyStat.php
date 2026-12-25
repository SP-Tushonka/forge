<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\StatsSubject;
use Carbon\CarbonImmutable;
use Database\Factories\SiteDailyStatFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * The totals of all mods or all addons for one UTC day and one SPT line.
 *
 * @property int $id
 * @property string $date UTC day, Y-m-d
 * @property StatsSubject $kind
 * @property int $spt_line Encoded as in SptLine
 * @property int $new_items
 * @property int $updates
 * @property int $downloads
 * @property int $views
 * @property int $bytes
 * @property int $files_without_size
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
final class SiteDailyStat extends Model
{
    /** @use HasFactory<SiteDailyStatFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'kind' => StatsSubject::class,
            'spt_line' => 'integer',
            'new_items' => 'integer',
            'updates' => 'integer',
            'downloads' => 'integer',
            'views' => 'integer',
            'bytes' => 'integer',
            'files_without_size' => 'integer',
        ];
    }
}
