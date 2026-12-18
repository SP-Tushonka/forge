<?php

declare(strict_types=1);

namespace App\Actions\Collaborators;

use App\Enums\CollaboratorPermission;
use App\Enums\TrackingEventType;
use App\Exceptions\CollaboratorActionException;
use App\Models\Collaborator;
use App\Models\CollaboratorInvitation;
use App\Models\User;
use App\Notifications\CollaboratorInvitationAnsweredNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class AcceptCollaboratorInvitation
{
    use HandlesTeamChanges;

    /**
     * An invite is only as good as its sender is now: each offered box survives only if whoever last saved the invite
     * could grant it right now. An empty list means the invite is void. Loads the subject's memberships so the sender's
     * boxes are checked without a query per box.
     *
     * @return list<CollaboratorPermission>
     */
    public static function survivingPermissions(CollaboratorInvitation $invitation): array
    {
        $subject = $invitation->authorable;
        $sender = $invitation->invitedBy;

        if (! $sender instanceof User) {
            return [];
        }

        $subject->loadMissing('memberships.grants');
        $gate = Gate::forUser($sender);

        if ($gate->denies('manageTeam', [Collaborator::class, $subject])) {
            return [];
        }

        return array_values($invitation->permissions
            ->filter(fn (CollaboratorPermission $permission): bool => $gate->allows('grant', [Collaborator::class, $subject, $permission]))
            ->all());
    }

    public function execute(CollaboratorInvitation $invitation, User $invitee): Collaborator
    {
        Gate::forUser($invitee)->authorize('respond', [Collaborator::class, $invitation]);

        $accepted = DB::transaction(fn (): ?array => $this->accept($invitation, $invitee));

        throw_if($accepted === null, CollaboratorActionException::because(__('This invite is no longer available.')));

        [$membership, $sender] = $accepted;
        $subject = $membership->authorable;

        // Forgotten again after commit: a request between addCollaborator and the commit could re-cache the old ids.
        $subject::forgetCollaboratorCaches($invitee->id);

        $this->record(TrackingEventType::COLLABORATOR_ACCEPT, $subject, $invitee, [
            'invited_by_id' => $sender->id,
            'permissions' => self::permissionValues($membership->permissions()),
        ]);

        $sender->notify(new CollaboratorInvitationAnsweredNotification($subject->name, $subject->detail_url, $invitee->name, accepted: true));

        return $membership;
    }

    /**
     * Null when the invite is gone or void. A void invite is deleted here, so the deletion commits even though the
     * caller then refuses.
     *
     * @return array{Collaborator, User}|null
     */
    private function accept(CollaboratorInvitation $invitation, User $invitee): ?array
    {
        // The subject row before the invitation, the order every team write locks in, so none of them can deadlock. It
        // is also InviteCollaborator's lock, so the member count below can't be raced. Nothing is read before the
        // locks: on MySQL the first plain read fixes the transaction's snapshot.
        $subject = $invitation->authorable()->lockForUpdate()->first();
        $invitation = CollaboratorInvitation::query()->lockForUpdate()->find($invitation->id);

        if (! $invitation instanceof CollaboratorInvitation) {
            return null;
        }

        if (! $subject instanceof Model) {
            $invitation->delete();

            return null;
        }

        $invitation->setRelation('authorable', $subject)->load('invitedBy');

        $permissions = self::survivingPermissions($invitation);
        $subject = $invitation->authorable;
        $sender = $invitation->invitedBy;

        if ($permissions === [] || ! $sender instanceof User || $invitee->id === $subject->owner_id || $subject->membershipFor($invitee) instanceof Collaborator) {
            $invitation->delete();

            return null;
        }

        /** @var list<int> $memberIds */
        $memberIds = $subject->memberships->pluck('user_id')->all();

        throw_if(
            $this->hasBlockRelationship($invitee, array_values(array_filter([$subject->owner_id, ...$memberIds]))),
            CollaboratorActionException::because(__("You can't join this team.")),
        );

        throw_if(
            count($memberIds) >= InviteCollaborator::TEAM_LIMIT,
            CollaboratorActionException::because(__('This team is full.')),
        );

        $membership = $subject->addCollaborator($invitee, $permissions);
        $invitation->delete();

        return [$membership->setRelation('authorable', $subject), $sender];
    }
}
