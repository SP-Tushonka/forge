<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\UserRole;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Date;

/**
 * @extends Factory<UserRole>
 */
final class UserRoleFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'short_name' => fake()->word(),
            'description' => fake()->text(),
            'color_class' => fake()->randomElement(['sky', 'red', 'green', 'emerald', 'lime']),
            'icon' => fake()->randomElement(['shield-check', 'star', 'wrench', 'flag']),
            'created_at' => Date::now(),
            'updated_at' => Date::now(),
        ];
    }

    /**
     * Define the "staff" role.
     */
    public function staff(): static
    {
        return $this->state(fn (array $attributes): array => [
            'name' => 'Staff',
            'short_name' => 'Staff',
            'description' => 'A staff member has full access to the site.',
            'color_class' => 'red',
            'icon' => 'shield-check',
        ]);
    }

    /**
     * Define the "senior moderator" role.
     */
    public function seniorModerator(): static
    {
        return $this->state(fn (array $attributes): array => [
            'name' => 'Senior Moderator',
            'short_name' => 'Sr. Mod',
            'description' => 'A senior moderator can moderate content and ban users.',
            'color_class' => 'orange',
            'icon' => 'shield-exclamation',
        ]);
    }

    /**
     * Define the "moderator" role.
     */
    public function moderator(): static
    {
        return $this->state(fn (array $attributes): array => [
            'name' => 'Moderator',
            'short_name' => 'Mod',
            'description' => 'A moderator can moderate user content.',
            'color_class' => 'orange',
            'icon' => 'wrench',
        ]);
    }
}
