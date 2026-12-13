<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\DiscordBotStatus;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DiscordBotStatus>
 */
final class DiscordBotStatusFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'id' => 1,
            'beat_at' => now(),
            'state' => 'ok',
            'detail' => null,
        ];
    }

    public function healthy(): static
    {
        return $this->state(['beat_at' => now(), 'state' => 'ok', 'detail' => null]);
    }

    public function stale(): static
    {
        return $this->state(['beat_at' => now()->subSeconds(301), 'state' => 'ok', 'detail' => null]);
    }

    public function misconfigured(): static
    {
        return $this->state(['beat_at' => now(), 'state' => 'misconfigured', 'detail' => 'Missing Manage Threads permission']);
    }
}
