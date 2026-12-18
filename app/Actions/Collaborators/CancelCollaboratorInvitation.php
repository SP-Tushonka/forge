<?php

declare(strict_types=1);

namespace App\Actions\Collaborators;

use App\Enums\TrackingEventType;
use App\Exceptions\CollaboratorActionException;
use App\Models\Collaborator;
use App\Models\CollaboratorInvitation;
use App\Models\User;
use App\Support\DataTransferObjects\StaffModeration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class CancelCollaboratorInvitation
{
    use HandlesTeamChanges;

    public function execute(CollaboratorInvitation $invitation, User $actor, ?StaffModeration $moderation = null): void
    {
        [$invitation, $moderation] = DB::transaction(function () use ($invitation, $actor, $moderation): array {
            $subject = $this->lockSubject($invitation);
            $locked = CollaboratorInvitation::query()->with('user')->lockForUpdate()->find($invitation->id)
                ?? throw CollaboratorActionException::because(__('This invite is no longer pending.'));
            $locked->setRelation('authorable', $subject);

            Gate::forUser($actor)->authorize('cancel', [Collaborator::class, $locked]);

            $moderation = $this->moderationFor($locked->authorable, $actor, $moderation);

            $locked->delete();

            return [$locked, $moderation];
        });

        $this->record(TrackingEventType::COLLABORATOR_CANCEL, $invitation->authorable, $invitation->user, [
            'permissions' => self::permissionValues(array_values($invitation->permissions->all())),
        ], $moderation);
    }
}
