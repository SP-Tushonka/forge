<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ModDiscordThreadStatus;
use App\Models\DiscordThread;
use App\Models\Mod;
use App\Models\ModDiscordThread;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ModDiscordThread>
 */
final class ModDiscordThreadFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'mod_id' => Mod::factory(),
            'discord_thread_id' => DiscordThread::factory(),
            'status' => ModDiscordThreadStatus::Pending,
            'requested_by_user_id' => User::factory(),
        ];
    }

    public function approved(): static
    {
        return $this->state([
            'status' => ModDiscordThreadStatus::Approved,
            'reviewed_by_user_id' => User::factory()->moderator(),
            'reviewed_at' => now(),
        ]);
    }

    public function denied(): static
    {
        return $this->state([
            'status' => ModDiscordThreadStatus::Denied,
            'reviewed_by_user_id' => User::factory()->moderator(),
            'reviewed_at' => now(),
            'reason' => fake()->sentence(),
        ]);
    }
}
