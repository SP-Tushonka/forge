<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ModSptLineDailyDownloadFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Override;

/**
 * @property int $id
 * @property int $mod_id
 * @property string $date UTC day, Y-m-d
 * @property int $spt_line
 * @property int $downloads
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Mod $mod
 */
final class ModSptLineDailyDownload extends Model
{
    /** @use HasFactory<ModSptLineDailyDownloadFactory> */
    use HasFactory;

    /**
     * The mod these downloads belong to.
     *
     * @return BelongsTo<Mod, $this>
     */
    public function mod(): BelongsTo
    {
        return $this->belongsTo(Mod::class);
    }

    /**
     * The attributes that should be cast to native types.
     *
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'spt_line' => 'integer',
            'downloads' => 'integer',
        ];
    }
}
