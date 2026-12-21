<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\AddonVersion;
use App\Models\AddonVersionDailyDownload;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AddonVersionDailyDownload>
 */
final class AddonVersionDailyDownloadFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'addon_version_id' => AddonVersion::factory(),
            'addon_id' => fn (array $attributes): mixed => AddonVersion::query()
                ->withoutGlobalScopes()
                ->whereKey($attributes['addon_version_id'])
                ->value('addon_id'),
            'date' => CarbonImmutable::now('UTC')->toDateString(),
            'downloads' => fake()->numberBetween(0, 500),
        ];
    }
}
