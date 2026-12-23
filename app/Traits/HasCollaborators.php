<?php

declare(strict_types=1);

namespace App\Traits;

use App\Enums\CollaboratorPermission;
use App\Enums\PublishingBlockKind;
use App\Models\Collaborator;
use App\Models\CollaboratorGrant;
use App\Models\CollaboratorInvitation;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * @mixin Model
 */
trait HasCollaborators
{
    public static function forgetCollaboratorCaches(int $userId): void
    {
        Cache::forget(sprintf('user:%d:authored-mod-ids', $userId));
        Cache::forget(sprintf('user:%d:authored-addon-ids', $userId));
    }

    /**
     * The accepted members, as users.
     *
     * @return MorphToMany<User, $this>
     */
    public function collaborators(): MorphToMany
    {
        return $this->morphToMany(User::class, 'authorable', 'collaborators')->withTimestamps();
    }

    /**
     * @return MorphMany<Collaborator, $this>
     */
    public function memberships(): MorphMany
    {
        return $this->morphMany(Collaborator::class, 'authorable');
    }

    /**
     * @return MorphMany<CollaboratorInvitation, $this>
     */
    public function collaboratorInvitations(): MorphMany
    {
        return $this->morphMany(CollaboratorInvitation::class, 'authorable');
    }

    /**
     * The owner or an accepted member.
     */
    public function isCollaborator(?User $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        if ($user->id === $this->owner_id) {
            return true;
        }

        if ($this->relationLoaded('collaborators')) {
            return $this->collaborators->contains('id', $user->id);
        }

        if ($this->relationLoaded('memberships')) {
            return $this->memberships->contains('user_id', $user->id);
        }

        return $this->memberships()->where('user_id', $user->id)->exists();
    }

    public function collaboratorCan(?User $user, CollaboratorPermission $permission): bool
    {
        if (! $user instanceof User || ! $permission->appliesTo($this)) {
            return false;
        }

        $holds = $user->id === $this->owner_id || ($this->membershipFor($user)?->holds($permission) ?? false);

        // The block is checked last, so only someone who would otherwise hold the right costs a lookup.
        return $holds && ! $user->isBlockedFromPublishing(PublishingBlockKind::for($this));
    }

    public function membershipFor(User $user): ?Collaborator
    {
        if ($this->relationLoaded('memberships')) {
            return $this->memberships->firstWhere('user_id', $user->id);
        }

        return $this->memberships()->where('user_id', $user->id)->first();
    }

    /**
     * The owner (if any) plus the members holding the permission, leaving out anyone blocked from this kind.
     *
     * @return Collection<int, User>
     */
    public function collaboratorsWith(CollaboratorPermission $permission): Collection
    {
        if (! $permission->appliesTo($this)) {
            return new Collection;
        }

        $members = User::query()
            ->whereIn('id', $this->memberships()
                ->whereHas('grants', fn ($query) => $query->where('permission', $permission->value))
                ->select('user_id'))
            ->get();

        $owner = $this->owner_id === null ? null : User::query()->find($this->owner_id);

        $holders = new Collection(collect([$owner])->merge($members)->filter()->unique('id')->values()->all());
        $holders->loadMissing('publishingBlocks');
        $kind = PublishingBlockKind::for($this);

        return $holders->reject(fn (User $user): bool => $user->isBlockedFromPublishing($kind))->values();
    }

    /**
     * The accepted members split for the public page: those holding Manage versions, then everyone else, each sorted
     * by name.
     *
     * @return array{0: Collection<int, User>, 1: Collection<int, User>}
     */
    public function maintainersAndCollaborators(): array
    {
        $maintainerIds = $this->memberships
            ->filter(fn (Collaborator $membership): bool => $membership->holds(CollaboratorPermission::ManageVersions))
            ->pluck('user_id');

        $isMaintainer = fn (User $user): bool => $maintainerIds->contains($user->id);
        $sorted = $this->collaborators->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE);

        return [$sorted->filter($isMaintainer)->values(), $sorted->reject($isMaintainer)->values()];
    }

    /**
     * Adds the user straight to the team, replacing any permissions they already hold. Null means the maintainer preset.
     *
     * @param  list<CollaboratorPermission>|null  $permissions
     */
    public function addCollaborator(User $user, ?array $permissions = null): Collaborator
    {
        throw_if($user->id === $this->owner_id, InvalidArgumentException::class, 'The owner cannot be added as a collaborator.');

        $permissions ??= CollaboratorPermission::maintainerPreset($this);

        $membership = DB::transaction(function () use ($user, $permissions): Collaborator {
            $membership = $this->memberships()->firstOrCreate(['user_id' => $user->id]);

            // Team members can't be banned, so a ban from before they joined goes.
            $this->commentBans()->where('user_id', $user->id)->delete();

            $membership->grants()->whereNotIn('permission', array_map(fn (CollaboratorPermission $permission): string => $permission->value, $permissions))->delete();

            $held = $membership->grants()->get()->map(fn (CollaboratorGrant $grant): string => $grant->permission->value)->all();
            foreach ($permissions as $permission) {
                if (! in_array($permission->value, $held, true)) {
                    $membership->grants()->create(['permission' => $permission]);
                }
            }

            return $membership;
        });

        $membership->unsetRelation('grants');
        $this->unsetRelation('memberships')->unsetRelation('collaborators')->unsetRelation('commentBans');
        self::forgetCollaboratorCaches($user->id);

        return $membership;
    }

    /**
     * Whether staff are acting on this subject without the rights a team member would have: lacking the permission,
     * or, with null, for owner-only actions, not the owner.
     */
    public function staffModeration(User $user, ?CollaboratorPermission $permission): bool
    {
        if (! $user->isModOrAdmin()) {
            return false;
        }

        if ($permission instanceof CollaboratorPermission) {
            return ! $this->collaboratorCan($user, $permission);
        }

        return $user->id !== $this->owner_id;
    }
}
