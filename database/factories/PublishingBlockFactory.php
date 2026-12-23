<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\PublishingBlockKind;
use App\Models\PublishingBlock;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PublishingBlock>
 */
final class PublishingBlockFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'kind' => PublishingBlockKind::Mod,
            'blocked_by_id' => User::factory()->admin(),
            'reason' => fake()->sentence(),
        ];
    }

    public function addons(): static
    {
        return $this->state(fn (): array => ['kind' => PublishingBlockKind::Addon]);
    }
}
