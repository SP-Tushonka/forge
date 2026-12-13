<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\DiscordViewer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DiscordViewer>
 */
final class DiscordViewerFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'discord_user_id' => fake()->unique()->numberBetween(1_100_000_000_000_000_000, 1_400_000_000_000_000_000),
        ];
    }
}
