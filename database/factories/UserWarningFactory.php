<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\User;
use App\Models\UserWarning;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UserWarning>
 */
final class UserWarningFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'issued_by_id' => User::factory()->moderator(),
            'reason' => fake()->sentence(),
            'user_message' => fake()->sentence(),
            'expires_at' => now()->addYears(UserWarning::LIFETIME_YEARS),
        ];
    }

    public function expired(): static
    {
        return $this->state(fn (): array => ['expires_at' => now()->subDay()]);
    }
}
