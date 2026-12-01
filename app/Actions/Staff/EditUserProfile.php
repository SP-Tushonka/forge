<?php

declare(strict_types=1);

namespace App\Actions\Staff;

use App\Enums\TrackingEventType;
use App\Exceptions\StaffActionException;
use App\Facades\Track;
use App\Models\User;
use App\Rules\NotReservedUserName;
use App\Services\ModeratorChatService;
use App\Support\StaffActionLimiter;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class EditUserProfile
{
    public function execute(User $staff, User $target, string $name, string $about, string $reason, string $userMessage): void
    {
        Gate::forUser($staff)->authorize('editProfile', $target);

        $current = ['name' => $target->name, 'about' => $target->about];
        $updates = [];
        $changes = [];

        foreach (['name' => $name, 'about' => $about] as $field => $value) {
            $new = mb_trim($value);

            // Trimmed on both sides: stray whitespace in legacy data is not an edit the staff member made.
            if (mb_trim($current[$field]) !== $new) {
                $updates[$field] = $new;
                $changes[$field] = ['old' => $current[$field], 'new' => $new];
            }
        }

        // Before the limiter, so an accidental no-op submit does not spend the staff member's budget.
        if ($updates === []) {
            throw StaffActionException::because('Nothing changed.');
        }

        // Only the edited fields: a legacy bio over today's limit must not block a rename.
        $rules = [
            'name' => ['required', 'string', 'max:255', Rule::unique('users', 'name')->ignore($target->id), new NotReservedUserName],
            'about' => ['nullable', 'string', 'max:500'],
        ];

        Validator::make($updates, array_intersect_key($rules, $updates))->validate();

        if (StaffActionLimiter::tooManyAttempts($staff)) {
            throw StaffActionException::because('Too many staff actions. Try again in '.StaffActionLimiter::availableIn($staff).' seconds.');
        }

        StaffActionLimiter::hit($staff);

        $target->forceFill($updates)->save();

        $event = Track::eventSync(
            TrackingEventType::USER_PROFILE_EDIT,
            $target,
            ['changes' => $changes],
            isModerationAction: true,
            reason: $reason,
        );

        resolve(ModeratorChatService::class)->postActionEntry($event, $target, $userMessage);
    }
}
