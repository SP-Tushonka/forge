<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CollaboratorPermission;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Override;

/**
 * @property int $id
 * @property int $collaborator_id
 * @property CollaboratorPermission $permission
 * @property-read Collaborator $collaborator
 */
final class CollaboratorGrant extends Model
{
    public $timestamps = false;

    protected $table = 'collaborator_permissions';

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
