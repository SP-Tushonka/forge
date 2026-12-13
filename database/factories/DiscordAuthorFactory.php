<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\DiscordAuthor;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DiscordAuthor>
 */
final class DiscordAuthorFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'id' => fake()->unique()->numberBetween(1_100_000_000_000_000_000, 1_400_000_000_000_000_000),
            'display_name' => fake()->userName(),
            'avatar' => null,
            'color' => null,
            'is_bot' => false,
        ];
    }

    public function bot(): static
    {
        return $this->state(['is_bot' => true]);
    }
}
