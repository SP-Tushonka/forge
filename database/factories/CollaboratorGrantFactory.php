<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\CollaboratorPermission;
use App\Models\Collaborator;
use App\Models\CollaboratorGrant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CollaboratorGrant>
 */
final class CollaboratorGrantFactory extends Factory
{
    public function definition(): array
    {
        return [
            'collaborator_id' => Collaborator::factory(),
            'permission' => CollaboratorPermission::EditDetails,
        ];
    }
}
