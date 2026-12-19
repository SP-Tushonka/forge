<?php

declare(strict_types=1);

namespace App\Actions\Collaborators;

use App\Enums\CollaboratorPermission;
use App\Enums\TrackingEventType;
use App\Exceptions\CollaboratorActionException;
use App\Facades\Track;
use App\Models\Addon;
use App\Models\Collaborator;
use App\Models\CollaboratorInvitation;
use App\Models\Mod;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Services\ModeratorChatService;
use App\Support\DataTransferObjects\StaffModeration;
use Illuminate\Database\Eloquent\Model;

trait HandlesTeamChanges
{
    /**
     * Deduplicated, in the matrix's order.
     *
     * @param  list<CollaboratorPermission>  $permissions
     * @return list<CollaboratorPermission>
     */
    private static function inEnumOrder(array $permissions): array
    {
        return array_values(array_filter(
            CollaboratorPermission::cases(),
            fn (CollaboratorPermission $permission): bool => in_array($permission, $permissions, true),
        ));
    }

    /**
     * @param  list<CollaboratorPermission>  $permissions
     * @return list<string>
     */
    private static function permissionValues(array $permissions): array
    {
        return array_map(fn (CollaboratorPermission $permission): string => $permission->value, $permissions);
    }

    /**
     * Locks the subject the row belongs to. Every team write takes this lock before any team row, so none of them can
     * deadlock. Call it before any other read: on MySQL the first plain read fixes the transaction's snapshot.
     */
    private function lockSubject(Collaborator|CollaboratorInvitation $row): ?Model
    {
        return $row->authorable()->withoutGlobalScopes()->lockForUpdate()->first();
    }

    /**
     * The moderation to log, or null when the actor could make the change without staff powers: staff are moderating
     * unless they are the owner or hold ManageCollaborators and every box involved. An owner-only part (unticking
     * ManageCollaborators, removing a manager) is a moderation for any staff member who isn't the owner.
     *
     * @param  list<CollaboratorPermission>  $permissions  The boxes the change offers, grants or revokes.
     */
    private function moderationFor(Mod|Addon $subject, User $actor, ?StaffModeration $moderation, array $permissions = [], bool $ownerOnly = false): ?StaffModeration
    {
        $isModeration = $subject->staffModeration($actor, CollaboratorPermission::ManageCollaborators)
            || ($ownerOnly && $subject->staffModeration($actor, null))
            || array_any($permissions, fn (CollaboratorPermission $permission): bool => $subject->staffModeration($actor, $permission));

        if (! $isModeration) {
            return null;
        }

        throw_unless(
            $moderation instanceof StaffModeration && filled($moderation->reason) && filled($moderation->userMessage),
            CollaboratorActionException::because(__('Staff changes to a team need a reason and a message to the user.')),
        );

        return $moderation;
    }

    /**
     * A moderation also messages the owner and the affected user. They are named explicitly because a member who has
     * just been removed is no longer one of the subject's chat recipients.
     *
     * @param  array<string, mixed>  $data
     */
    private function record(TrackingEventType $type, Mod|Addon $subject, User $affected, array $data = [], ?StaffModeration $moderation = null): TrackingEvent
    {
        $event = Track::eventSync(
            $type,
            $subject,
            ['user_id' => $affected->id, ...$data],
            isModerationAction: $moderation instanceof StaffModeration,
            reason: $moderation?->reason,
        );

        if ($moderation instanceof StaffModeration) {
            resolve(ModeratorChatService::class)->postActionEntry(
                $event,
                $subject,
                $moderation->userMessage,
                collect([$subject->owner, $affected])->filter(),
            );
        }

        return $event;
    }

    /**
     * Whether the user has blocked, or is blocked by, any of the given users.
     *
     * @param  list<int>  $userIds
     */
    private function hasBlockRelationship(User $user, array $userIds): bool
    {
        if ($user->blocking()->whereIn('blocked_id', $userIds)->exists()) {
            return true;
        }

        return $user->blockedBy()->whereIn('blocker_id', $userIds)->exists();
    }
}
