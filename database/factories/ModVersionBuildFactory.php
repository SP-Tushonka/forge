<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Date;

/**
 * @extends Factory<ModVersionBuild>
 */
final class ModVersionBuildFactory extends Factory
{
    public function definition(): array
    {
        return [
            'mod_version_id' => ModVersion::factory(),
            'link' => 'https://example.com/'.fake()->slug().'.7z',
            'spt_version_constraint' => '~4.0.0',
            'content_length' => fake()->numberBetween(1024, 50 * 1024 * 1024),
            'subscribers_notified_at' => Date::now(),
            'discord_notification_sent' => true,
        ];
    }

    /**
     * Indicate that the build should be disabled.
     */
    public function disabled(): static
    {
        return $this->state(fn (array $attributes): array => [
            'disabled' => true,
        ]);
    }

    /**
     * Indicate that the build is hidden until its file passes the check.
     */
    public function held(): static
    {
        return $this->state(fn (array $attributes): array => [
            'held_at' => Date::now(),
        ]);
    }

    /**
     * Indicate that the build has no SPT range.
     */
    public function legacy(): static
    {
        return $this->state(fn (array $attributes): array => [
            'spt_version_constraint' => '',
        ]);
    }

    /**
     * Indicate that subscribers and Discord have not been notified about the build yet.
     */
    public function unannounced(): static
    {
        return $this->state(fn (array $attributes): array => [
            'subscribers_notified_at' => null,
            'discord_notification_sent' => false,
        ]);
    }
}
