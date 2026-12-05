<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CollaboratorPermission;
use App\Models\Scopes\PublishedScope;
use Carbon\CarbonImmutable;
use Database\Factories\CollaboratorInvitationFactory;
use Illuminate\Database\Eloquent\Casts\AsEnumCollection;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Override;

/**
 * @property int $id
 * @property string $authorable_type
 * @property int $authorable_id
 * @property int $user_id
 * @property int|null $invited_by_id
 * @property Collection<int, CollaboratorPermission> $permissions
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Mod|Addon $authorable
 * @property-read User $user
 * @property-read User|null $invitedBy
 */
final class CollaboratorInvitation extends Model
{
    /** @use HasFactory<CollaboratorInvitationFactory> */
    use HasFactory;

    /**
     * @return MorphTo<Model, $this>
     */
    public function authorable(): MorphTo
    {
        return $this->morphTo()->withoutGlobalScope(PublishedScope::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_id');
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'authorable_id' => 'integer',
            'user_id' => 'integer',
            'invited_by_id' => 'integer',
            'permissions' => AsEnumCollection::of(CollaboratorPermission::class),
        ];
    }
}
