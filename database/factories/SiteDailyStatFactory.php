<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\StatsSubject;
use App\Models\SiteDailyStat;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Figures default to zero, so a test names the ones it adds up.
 *
 * @extends Factory<SiteDailyStat>
 */
final class SiteDailyStatFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'date' => CarbonImmutable::now('UTC')->toDateString(),
            'kind' => StatsSubject::Mod,
            'spt_line' => 4001,
            'new_items' => 0,
            'updates' => 0,
            'downloads' => 0,
            'views' => 0,
            'bytes' => 0,
            'files_without_size' => 0,
        ];
    }
}
