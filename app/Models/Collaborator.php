<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CollaboratorPermission;
use App\Models\Scopes\PublishedScope;
use Carbon\CarbonImmutable;
use Database\Factories\CollaboratorFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Override;

/**
 * @property int $id
 * @property string $authorable_type
 * @property int $authorable_id
 * @property int $user_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Mod|Addon $authorable
 * @property-read User $user
 * @property-read Collection<int, CollaboratorGrant> $grants
 */
#[Table(name: 'collaborators')]
final class Collaborator extends Model
{
    /** @use HasFactory<CollaboratorFactory> */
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
     * @return HasMany<CollaboratorGrant, $this>
     */
    public function grants(): HasMany
    {
        return $this->hasMany(CollaboratorGrant::class);
    }

    public function holds(CollaboratorPermission $permission): bool
    {
        return in_array($permission, $this->permissions(), true);
    }

    /**
     * @return list<CollaboratorPermission>
     */
    public function permissions(): array
    {
        $grants = $this->relationLoaded('grants') ? $this->grants : $this->grants()->get();

        return array_values($grants->map(fn (CollaboratorGrant $grant): CollaboratorPermission => $grant->permission)->all());
    }

    public function isManager(): bool
    {
        return $this->holds(CollaboratorPermission::ManageCollaborators);
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'authorable_id' => 'integer',
            'user_id' => 'integer',
        ];
    }
}
