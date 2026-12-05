<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\CollaboratorPermission;
use App\Models\CollaboratorInvitation;
use App\Models\Mod;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CollaboratorInvitation>
 */
final class CollaboratorInvitationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'authorable_type' => Mod::class,
            'authorable_id' => Mod::factory(),
            'user_id' => User::factory(),
            'invited_by_id' => User::factory(),
            'permissions' => CollaboratorPermission::collaboratorPreset(),
        ];
    }

    /**
     * @param  list<CollaboratorPermission>  $permissions
     */
    public function withPermissions(array $permissions): self
    {
        return $this->state(['permissions' => $permissions]);
    }
}
