<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Override;

/**
 * @property int $id
 * @property int $mod_version_build_id
 * @property int $spt_version_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read ModVersionBuild $modVersionBuild
 * @property-read SptVersion $sptVersion
 */
final class ModVersionBuildSptVersion extends Pivot
{
    /** @use HasFactory<Factory<ModVersionBuildSptVersion>> */
    use HasFactory;

    public $incrementing = true;

    public $timestamps = true;

    /**
     * Get the build associated with this pivot.
     *
     * @return BelongsTo<ModVersionBuild, $this>
     */
    public function modVersionBuild(): BelongsTo
    {
        return $this->belongsTo(ModVersionBuild::class);
    }

    /**
     * Get the SPT version associated with this pivot.
     *
     * @return BelongsTo<SptVersion, $this>
     */
    public function sptVersion(): BelongsTo
    {
        return $this->belongsTo(SptVersion::class);
    }

    /**
     * The attributes that should be cast.
     *
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
