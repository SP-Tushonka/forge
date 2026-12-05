<?php

declare(strict_types=1);

namespace App\Actions\Collaborators;

use App\Enums\CollaboratorMembershipChange;
use App\Enums\TrackingEventType;
use App\Exceptions\CollaboratorActionException;
use App\Models\Collaborator;
use App\Models\User;
use App\Notifications\CollaboratorMembershipChangedNotification;
use App\Support\DataTransferObjects\StaffModeration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class RemoveCollaborator
{
    use HandlesTeamChanges;

    public function execute(Collaborator $membership, User $actor, ?StaffModeration $moderation = null): void
    {
        [$membership, $moderation] = DB::transaction(function () use ($membership, $actor, $moderation): array {
            $subject = $this->lockSubject($membership);
            $locked = Collaborator::query()->with(['grants', 'user'])->lockForUpdate()->find($membership->id)
                ?? throw CollaboratorActionException::because(__('That member is no longer on the team.'));
            $locked->setRelation('authorable', $subject);

            // The policy and the moderation check read isManager() from the locked row: a manager can't be removed by
            // a manager who loaded the page before they were promoted.
            Gate::forUser($actor)->authorize('remove', [Collaborator::class, $locked]);

            $moderation = $this->moderationFor($locked->authorable, $actor, $moderation, ownerOnly: $locked->isManager());

            $locked->delete();

            return [$locked, $moderation];
        });

        $subject = $membership->authorable;
        $subject::forgetCollaboratorCaches($membership->user_id);

        $this->record(TrackingEventType::COLLABORATOR_REMOVE, $subject, $membership->user, [
            'permissions' => self::permissionValues($membership->permissions()),
        ], $moderation);

        $membership->user->notify(new CollaboratorMembershipChangedNotification(
            CollaboratorMembershipChange::Removed,
            $subject->name,
            $subject->detail_url,
            reason: $moderation?->reason,
        ));
    }
}
