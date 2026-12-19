<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Mod;
use App\Models\ModSptLineDailyDownload;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ModSptLineDailyDownload>
 */
final class ModSptLineDailyDownloadFactory extends Factory
{
    public function definition(): array
    {
        return [
            'mod_id' => Mod::factory(),
            'date' => fake()->unique()->date(),
            'spt_line' => 0,
            'downloads' => fake()->numberBetween(1, 500),
        ];
    }
}
