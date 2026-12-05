<?php

declare(strict_types=1);

namespace App\Actions\Collaborators;

use App\Enums\TrackingEventType;
use App\Exceptions\CollaboratorActionException;
use App\Models\Collaborator;
use App\Models\CollaboratorInvitation;
use App\Models\User;
use App\Notifications\CollaboratorInvitationAnsweredNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class DeclineCollaboratorInvitation
{
    use HandlesTeamChanges;

    public function execute(CollaboratorInvitation $invitation, User $invitee): void
    {
        $invitation = DB::transaction(function () use ($invitation, $invitee): CollaboratorInvitation {
            $subject = $this->lockSubject($invitation);
            $locked = CollaboratorInvitation::query()->with('invitedBy')->lockForUpdate()->find($invitation->id)
                ?? throw CollaboratorActionException::because(__('This invite is no longer available.'));
            $locked->setRelation('authorable', $subject);

            Gate::forUser($invitee)->authorize('respond', [Collaborator::class, $locked]);

            $locked->delete();

            return $locked;
        });

        $subject = $invitation->authorable;

        $this->record(TrackingEventType::COLLABORATOR_DECLINE, $subject, $invitee);

        $invitation->invitedBy?->notify(new CollaboratorInvitationAnsweredNotification($subject->name, $subject->detail_url, $invitee->name, accepted: false));
    }
}
