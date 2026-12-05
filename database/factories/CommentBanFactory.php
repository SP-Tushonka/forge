<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\CommentBan;
use App\Models\Mod;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CommentBan>
 */
final class CommentBanFactory extends Factory
{
    public function definition(): array
    {
        return [
            'bannable_type' => Mod::class,
            'bannable_id' => Mod::factory(),
            'user_id' => User::factory(),
            'banned_by' => User::factory(),
            'reason' => null,
            'expires_at' => null,
        ];
    }

    public function expired(): static
    {
        return $this->state(fn (): array => ['expires_at' => now()->subDay()]);
    }
}
