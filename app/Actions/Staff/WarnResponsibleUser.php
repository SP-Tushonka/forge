<?php

declare(strict_types=1);

namespace App\Actions\Staff;

use App\Models\User;
use App\Services\ModeratorChatService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class WarnResponsibleUser
{
    public const string PICK_REQUIRED = 'Pick who to warn.';

    public const string CANNOT_WARN = "This user can't be warned.";

    public const string REFUSED = "The action went through, but the warning wasn't issued: %s can no longer be warned.";

    public function __construct(
        private IssueWarning $issueWarning,
        private ModeratorChatService $chat,
    ) {}

    /**
     * @return Collection<int, User>
     */
    public function candidatesFor(User $staff, Model $subject): Collection
    {
        $recipients = $this->chat->recipientsFor($subject)->reject(fn (User $user): bool => $user->is($staff))->values();

        // The subject's relations are often narrowed to id and name, which hides the role the warn policy reads.
        $full = User::query()->findMany($recipients->pluck('id'))->keyBy('id');

        return $recipients->map(fn (User $user): ?User => $full->get($user->id))->filter()->values();
    }

    public function targetFor(User $staff, Model $subject, ?int $userId): User
    {
        if ($userId === null) {
            throw ValidationException::withMessages(['moderationWarnUserId' => self::PICK_REQUIRED]);
        }

        $target = $this->candidatesFor($staff, $subject)->firstWhere('id', $userId);

        if (! $target instanceof User || ! Gate::forUser($staff)->allows('warn', $target)) {
            throw ValidationException::withMessages(['moderationWarnUserId' => self::CANNOT_WARN]);
        }

        return $target;
    }

    public function execute(User $staff, User $target, string $reason, string $userMessage): bool
    {
        try {
            $this->issueWarning->execute($staff, $target, $reason, $userMessage);
        } catch (AuthorizationException|ModelNotFoundException) {
            return false;
        }

        return true;
    }
}
