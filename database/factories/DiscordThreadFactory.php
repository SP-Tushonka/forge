<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\DiscordThread;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DiscordThread>
 */
final class DiscordThreadFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'id' => fake()->unique()->numberBetween(1_100_000_000_000_000_000, 1_400_000_000_000_000_000),
            'name' => fake()->words(3, true),
            'owner_discord_id' => fake()->unique()->numberBetween(1_100_000_000_000_000_000, 1_400_000_000_000_000_000),
            'has_starter_message' => false,
            'archived' => false,
            'locked' => false,
            'backfilled_at' => now(),
        ];
    }
}
