<?php

declare(strict_types=1);

namespace App\Actions\Collaborators;

use App\Enums\CollaboratorPermission;
use App\Enums\TrackingEventType;
use App\Exceptions\CollaboratorActionException;
use App\Models\Addon;
use App\Models\Collaborator;
use App\Models\CollaboratorInvitation;
use App\Models\Mod;
use App\Models\User;
use App\Notifications\CollaboratorInvitationNotification;
use App\Support\DataTransferObjects\StaffModeration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class InviteCollaborator
{
    use HandlesTeamChanges;

    /**
     * Members plus pending invites.
     */
    public const int TEAM_LIMIT = 10;

    /**
     * @param  list<CollaboratorPermission>  $permissions
     */
    public function execute(Mod|Addon $subject, User $invitee, User $actor, array $permissions, ?StaffModeration $moderation = null): CollaboratorInvitation
    {
        $gate = Gate::forUser($actor);
        $gate->authorize('manageTeam', [Collaborator::class, $subject]);

        $permissions = self::inEnumOrder($permissions);

        throw_if($permissions === [], CollaboratorActionException::because(__('Choose at least one permission to offer.')));

        foreach ($permissions as $permission) {
            $gate->authorize('grant', [Collaborator::class, $subject, $permission]);
        }

        $moderation = $this->moderationFor($subject, $actor, $moderation, $permissions);

        $invitation = DB::transaction(function () use ($subject, $invitee, $actor, $permissions): CollaboratorInvitation {
            // Concurrent invites and accepts on one subject queue behind this row lock, so the seat count can't be raced.
            $locked = $subject->newQuery()->withoutGlobalScopes()->lockForUpdate()->findOrFail($subject->getKey());

            $this->guard($locked, $invitee);

            return $locked->collaboratorInvitations()->create([
                'user_id' => $invitee->id,
                'invited_by_id' => $actor->id,
                'permissions' => $permissions,
            ]);
        });

        $this->record(TrackingEventType::COLLABORATOR_INVITE, $subject, $invitee, [
            'permissions' => self::permissionValues($permissions),
        ], $moderation);

        $invitee->notify(new CollaboratorInvitationNotification($invitation));

        return $invitation;
    }

    private function guard(Mod|Addon $subject, User $invitee): void
    {
        /** @var list<int> $memberIds */
        $memberIds = $subject->memberships()->pluck('user_id')->all();
        /** @var list<int> $invitedIds */
        $invitedIds = $subject->collaboratorInvitations()->pluck('user_id')->all();

        throw_if(
            $invitee->id === $subject->owner_id,
            CollaboratorActionException::because(__('The owner is already on the team.')),
        );

        throw_if(
            in_array($invitee->id, $memberIds, true),
            CollaboratorActionException::because(__(':name is already on the team.', ['name' => $invitee->name])),
        );

        throw_if(
            in_array($invitee->id, $invitedIds, true),
            CollaboratorActionException::because(__(':name already has a pending invite.', ['name' => $invitee->name])),
        );

        // ?? because a user loaded with a column list has no system_key, and strict mode throws on reading it.
        throw_if(
            ($invitee->system_key ?? null) !== null,
            CollaboratorActionException::because(__("This account can't be invited.")),
        );

        throw_if(
            $this->hasBlockRelationship($invitee, array_values(array_filter([$subject->owner_id, ...$memberIds]))),
            CollaboratorActionException::because(__(":name can't be invited to this team.", ['name' => $invitee->name])),
        );

        throw_if(
            count($memberIds) + count($invitedIds) >= self::TEAM_LIMIT,
            CollaboratorActionException::because(__('This team is full: it already has :limit members and pending invites.', ['limit' => self::TEAM_LIMIT])),
        );
    }
}
