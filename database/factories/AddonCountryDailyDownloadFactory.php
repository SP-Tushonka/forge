<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Addon;
use App\Models\AddonCountryDailyDownload;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AddonCountryDailyDownload>
 */
final class AddonCountryDailyDownloadFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'addon_id' => Addon::factory(),
            'date' => CarbonImmutable::now('UTC')->toDateString(),
            'country_code' => fake()->countryCode(),
            'downloads' => fake()->numberBetween(1, 200),
        ];
    }
}
