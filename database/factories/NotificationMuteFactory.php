<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Mod;
use App\Models\NotificationMute;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<NotificationMute>
 */
final class NotificationMuteFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'mutable_type' => Mod::class,
            'mutable_id' => Mod::factory(),
        ];
    }
}
