<?php

declare(strict_types=1);

namespace App\Actions\Collaborators;

use App\Enums\TrackingEventType;
use App\Exceptions\CollaboratorActionException;
use App\Models\Collaborator;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class LeaveCollaboration
{
    use HandlesTeamChanges;

    public function execute(Collaborator $membership, User $user): void
    {
        $membership = DB::transaction(function () use ($membership, $user): Collaborator {
            $subject = $this->lockSubject($membership);
            $locked = Collaborator::query()->with('grants')->lockForUpdate()->find($membership->id)
                ?? throw CollaboratorActionException::because(__("You're no longer on this team."));
            $locked->setRelation('authorable', $subject);

            Gate::forUser($user)->authorize('leave', [Collaborator::class, $locked]);

            $locked->delete();

            return $locked;
        });

        $subject = $membership->authorable;
        $subject::forgetCollaboratorCaches($user->id);

        $this->record(TrackingEventType::COLLABORATOR_LEAVE, $subject, $user, [
            'permissions' => self::permissionValues($membership->permissions()),
        ]);
    }
}
