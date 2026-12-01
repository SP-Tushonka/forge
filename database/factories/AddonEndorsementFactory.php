<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Addon;
use App\Models\AddonEndorsement;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Date;

/**
 * @extends Factory<AddonEndorsement>
 */
final class AddonEndorsementFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $endorsedAt = Date::now()->subDays(random_int(0, 90))->subHours(random_int(0, 23));

        return [
            'user_id' => User::factory(),
            'addon_id' => Addon::factory(),
            'endorsed_at' => $endorsedAt,
            'revoked_at' => null,
            'created_at' => $endorsedAt,
            'updated_at' => $endorsedAt,
        ];
    }

    /**
     * An endorsement the user has since withdrawn. The anchor is kept so a re-endorsement reuses it.
     */
    public function revoked(): self
    {
        return $this->state(fn (array $attributes): array => [
            'revoked_at' => Date::now()->subDays(random_int(0, 5)),
        ]);
    }
}
