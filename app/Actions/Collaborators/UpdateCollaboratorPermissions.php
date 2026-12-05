<?php

declare(strict_types=1);

namespace App\Actions\Collaborators;

use App\Enums\CollaboratorMembershipChange;
use App\Enums\CollaboratorPermission;
use App\Enums\TrackingEventType;
use App\Exceptions\CollaboratorActionException;
use App\Models\Addon;
use App\Models\Collaborator;
use App\Models\CollaboratorInvitation;
use App\Models\Mod;
use App\Models\User;
use App\Notifications\CollaboratorMembershipChangedNotification;
use App\Support\DataTransferObjects\StaffModeration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Applies only the cells the actor changed, each re-checked against the rows as they are now, never the whole matrix:
 * otherwise a stale page could hand back a box someone else revoked meanwhile.
 */
final class UpdateCollaboratorPermissions
{
    use HandlesTeamChanges;

    /**
     * @param  list<array{target: 'member'|'invitation', id: int, permission: CollaboratorPermission, grant: bool}>  $changes
     */
    public function execute(Mod|Addon $subject, User $actor, array $changes, ?StaffModeration $moderation = null): void
    {
        Gate::forUser($actor)->authorize('manageTeam', [Collaborator::class, $subject]);

        if ($changes === []) {
            return;
        }

        $moderation = $this->moderationFor(
            $subject,
            $actor,
            $moderation,
            self::inEnumOrder(array_column($changes, 'permission')),
            ownerOnly: array_any($changes, fn (array $change): bool => $change['permission'] === CollaboratorPermission::ManageCollaborators && ! $change['grant']),
        );

        $diffs = DB::transaction(fn (): array => $this->apply($subject, $actor, $changes));

        foreach ($diffs as ['user' => $user, 'member' => $isMember, 'before' => $before, 'after' => $after, 'granted' => $granted, 'revoked' => $revoked]) {
            $this->record(TrackingEventType::COLLABORATOR_PERMISSIONS, $subject, $user, [
                'before' => self::permissionValues($before),
                'after' => self::permissionValues($after),
                'granted' => self::permissionValues($granted),
                'revoked' => self::permissionValues($revoked),
            ], $moderation);

            // A pending invitee isn't on the team yet; the accept page shows their boxes live.
            if (! $isMember) {
                continue;
            }

            $subject::forgetCollaboratorCaches($user->id);

            $user->notify(new CollaboratorMembershipChangedNotification(
                CollaboratorMembershipChange::PermissionsChanged,
                $subject->name,
                $subject->detail_url,
                self::labels($granted),
                self::labels($revoked),
                $moderation?->reason,
            ));
        }
    }

    /**
     * @param  list<CollaboratorPermission>  $permissions
     * @return list<string>
     */
    private static function labels(array $permissions): array
    {
        return array_map(fn (CollaboratorPermission $permission): string => $permission->label(), $permissions);
    }

    /**
     * Every cell is authorised before anything is written, so one denial leaves the whole save unapplied.
     *
     * @param  list<array{target: 'member'|'invitation', id: int, permission: CollaboratorPermission, grant: bool}>  $changes
     * @return list<array{user: User, member: bool, before: list<CollaboratorPermission>, after: list<CollaboratorPermission>, granted: list<CollaboratorPermission>, revoked: list<CollaboratorPermission>}>
     */
    private function apply(Mod|Addon $subject, User $actor, array $changes): array
    {
        // The subject row before any team row, the order every team write locks in, and before any plain read, which on
        // MySQL would fix the snapshot ahead of the lock. The actor's own boxes are then read once for every cell.
        $subject = $subject->newQuery()->withoutGlobalScopes()->lockForUpdate()->findOrFail($subject->getKey())
            ->loadMissing('memberships.grants');
        $targets = $this->freshTargets($subject, $changes);
        $gate = Gate::forUser($actor);
        $granted = [];
        $revoked = [];

        foreach ($changes as ['target' => $type, 'id' => $id, 'permission' => $permission, 'grant' => $grant]) {
            $key = $type.':'.$id;
            $target = $targets[$key]
                ?? throw CollaboratorActionException::because(__('The team changed while you were editing it. Reload the page and try again.'));

            $gate->authorize('changePermission', [Collaborator::class, $target, $permission, $grant]);

            $holds = $target instanceof Collaborator ? $target->holds($permission) : $target->permissions->contains($permission);

            if ($grant && ! $holds) {
                $granted[$key][] = $permission;
            } elseif (! $grant && $holds) {
                $revoked[$key][] = $permission;
            }
        }

        $diffs = [];
        foreach (array_unique([...array_keys($granted), ...array_keys($revoked)]) as $key) {
            $target = $targets[$key];
            $before = self::inEnumOrder($target instanceof Collaborator ? $target->permissions() : $target->permissions->values()->all());
            $grantedHere = self::inEnumOrder($granted[$key] ?? []);
            $revokedHere = self::inEnumOrder($revoked[$key] ?? []);
            $after = self::inEnumOrder([
                ...array_filter($before, fn (CollaboratorPermission $permission): bool => ! in_array($permission, $revokedHere, true)),
                ...$grantedHere,
            ]);

            $this->write($target, $actor, $after, $grantedHere, $revokedHere);

            $diffs[] = [
                'user' => $target->user,
                'member' => $target instanceof Collaborator,
                'before' => $before,
                'after' => $after,
                'granted' => $grantedHere,
                'revoked' => $revokedHere,
            ];
        }

        return $diffs;
    }

    /**
     * The changed rows, locked, keyed "member:{id}" / "invitation:{id}", each carrying the locked subject. Rows of
     * another subject are never found.
     *
     * @param  list<array{target: 'member'|'invitation', id: int, permission: CollaboratorPermission, grant: bool}>  $changes
     * @return array<string, Collaborator|CollaboratorInvitation>
     */
    private function freshTargets(Mod|Addon $subject, array $changes): array
    {
        $ids = fn (string $type): array => array_values(array_unique(array_column(
            array_filter($changes, fn (array $change): bool => $change['target'] === $type),
            'id',
        )));

        $members = $subject->memberships()
            ->with(['grants', 'user'])
            ->whereKey($ids('member'))
            ->lockForUpdate()
            ->get();

        $invitations = $subject->collaboratorInvitations()
            ->with('user')
            ->whereKey($ids('invitation'))
            ->lockForUpdate()
            ->get();

        $targets = [
            ...$members->keyBy(fn (Collaborator $member): string => 'member:'.$member->id)->all(),
            ...$invitations->keyBy(fn (CollaboratorInvitation $invitation): string => 'invitation:'.$invitation->id)->all(),
        ];

        foreach ($targets as $target) {
            $target->setRelation('authorable', $subject);
        }

        return $targets;
    }

    /**
     * Saving an invite makes the actor its sender, so it is only as good as their rights from now on.
     *
     * @param  list<CollaboratorPermission>  $after
     * @param  list<CollaboratorPermission>  $granted
     * @param  list<CollaboratorPermission>  $revoked
     */
    private function write(Collaborator|CollaboratorInvitation $target, User $actor, array $after, array $granted, array $revoked): void
    {
        if ($target instanceof CollaboratorInvitation) {
            $target->permissions = collect($after);
            $target->invited_by_id = $actor->id;
            $target->save();

            return;
        }

        if ($revoked !== []) {
            $target->grants()->whereIn('permission', self::permissionValues($revoked))->delete();
        }

        foreach ($granted as $permission) {
            $target->grants()->create(['permission' => $permission]);
        }
    }
}
