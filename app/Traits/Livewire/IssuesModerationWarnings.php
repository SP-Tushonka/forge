<?php

declare(strict_types=1);

namespace App\Traits\Livewire;

use App\Actions\Staff\WarnResponsibleUser;
use App\Models\User;
use Flux\Flux;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

trait IssuesModerationWarnings
{
    protected function moderationWarnTarget(Model $subject, bool $warn, ?int $userId): ?User
    {
        if (! $warn) {
            return null;
        }

        $staff = Auth::user();
        abort_unless($staff instanceof User, 403);

        try {
            return resolve(WarnResponsibleUser::class)->targetFor($staff, $subject, $userId);
        } catch (ValidationException $e) {
            Flux::toast(text: $e->validator->errors()->first('moderationWarnUserId') ?: $e->getMessage(), variant: 'warning');

            throw $e;
        }
    }

    protected function issueModerationWarning(?User $target, string $reason, string $userMessage): void
    {
        $staff = Auth::user();

        if (! $target instanceof User || ! $staff instanceof User) {
            return;
        }

        if (resolve(WarnResponsibleUser::class)->execute($staff, $target, $reason, $userMessage)) {
            Flux::toast(heading: 'User Warned', text: 'The warning has been issued.', variant: 'success');

            return;
        }

        Flux::toast(text: sprintf(WarnResponsibleUser::REFUSED, $target->name), variant: 'warning');
    }
}
