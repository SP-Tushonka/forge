<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Addon;
use App\Models\AddonDailyStat;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AddonDailyStat>
 */
final class AddonDailyStatFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'addon_id' => Addon::factory(),
            'date' => CarbonImmutable::now('UTC')->toDateString(),
            'downloads' => fake()->numberBetween(0, 500),
            'views' => fake()->numberBetween(0, 2000),
        ];
    }
}
