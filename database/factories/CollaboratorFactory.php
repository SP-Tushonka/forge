<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\CollaboratorPermission;
use App\Models\Collaborator;
use App\Models\Mod;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Collaborator>
 */
final class CollaboratorFactory extends Factory
{
    public function definition(): array
    {
        return [
            'authorable_type' => Mod::class,
            'authorable_id' => Mod::factory(),
            'user_id' => User::factory(),
        ];
    }

    /**
     * @param  list<CollaboratorPermission>  $permissions
     */
    public function withPermissions(array $permissions): self
    {
        return $this->afterCreating(function (Collaborator $collaborator) use ($permissions): void {
            foreach ($permissions as $permission) {
                $collaborator->grants()->create(['permission' => $permission]);
            }

            $collaborator->unsetRelation('grants');
        });
    }
}
