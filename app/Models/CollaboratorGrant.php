<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CollaboratorPermission;
use Database\Factories\CollaboratorGrantFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Override;

/**
 * @property int $id
 * @property int $collaborator_id
 * @property CollaboratorPermission $permission
 * @property-read Collaborator $collaborator
 */
#[Table(name: 'collaborator_permissions')]
#[WithoutTimestamps]
final class CollaboratorGrant extends Model
{
    /** @use HasFactory<CollaboratorGrantFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Collaborator, $this>
     */
    public function collaborator(): BelongsTo
    {
        return $this->belongsTo(Collaborator::class);
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'collaborator_id' => 'integer',
            'permission' => CollaboratorPermission::class,
        ];
    }
}
