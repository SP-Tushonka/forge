<?php

declare(strict_types=1);

namespace App\Actions\Staff;

use App\Enums\TrackingEventType;
use App\Facades\Track;
use App\Models\Ban;
use App\Models\User;
use App\Models\UserWarning;
use App\Services\ModeratorChatService;
use App\Support\DataTransferObjects\WarningOutcome;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

final readonly class IssueWarning
{
    public function __construct(
        private BanUser $banUser,
        private ModeratorChatService $chat,
    ) {}

    public function outcomeFor(User $target): WarningOutcome
    {
        $active = $target->warnings()->active()->count() + 1;
        $duration = UserWarning::banDurationFor($active);
        $endsAt = $duration === null ? null : BanUser::expiryFor($duration);
        $inForceEndsAt = $target->banInForce()?->expired_at;
        $longer = $endsAt instanceof CarbonInterface && $inForceEndsAt !== null && $inForceEndsAt->gte($endsAt) ? $inForceEndsAt : null;

        return new WarningOutcome($active, $duration, $endsAt, $longer);
    }

    public function execute(User $staff, User $target, string $reason, string $userMessage): UserWarning
    {
        Gate::forUser($staff)->authorize('warn', $target);

        /** @var array{0: UserWarning, 1: WarningOutcome, 2: ?Ban} $result */
        $result = DB::transaction(function () use ($staff, $target, $reason, $userMessage): array {
            $locked = User::query()->whereKey($target->id)->lockForUpdate()->firstOrFail();
            $locked->load('bans');
            Gate::forUser($staff)->authorize('warn', $locked);

            $outcome = $this->outcomeFor($locked);

            $warning = new UserWarning([
                'user_id' => $locked->id,
                'issued_by_id' => $staff->id,
                'reason' => $reason,
                'user_message' => $userMessage,
            ]);

            $ban = null;
            if ($outcome->addsBan()) {
                $ban = $this->banUser->createBan($staff, $locked, (string) $outcome->banDuration, $userMessage, ['active_warnings' => $outcome->activeWarnings]);
                $warning->ban_id = $ban->id;
            }

            $warning->save();

            return [$warning, $outcome, $ban];
        });

        [$warning, $outcome, $ban] = $result;

        if ($ban instanceof Ban) {
            // BanObserver forgot the cache inside the transaction, so a concurrent read may have cached the pre-commit state.
            Cache::forget(User::banStateCacheKey($target->id));
        }

        $event = Track::eventSync(TrackingEventType::USER_WARN, $target, isModerationAction: true, reason: $reason);

        $message = $userMessage."\n\n".sprintf(
            'You now have %d active %s. Warnings expire %d years after they are issued.',
            $outcome->activeWarnings,
            Str::plural('warning', $outcome->activeWarnings),
            UserWarning::LIFETIME_YEARS,
        );

        if ($ban instanceof Ban) {
            $message .= "\n\nBecause of this, your account has been banned ".UserWarning::banSpan((string) $outcome->banDuration).'.';
        }

        $this->chat->postActionEntry($event, $target, $message);

        if ($ban instanceof Ban) {
            $this->banUser->recordAndNotify($target, $ban, sprintf('Automatic ban: %d active warnings', $outcome->activeWarnings));
        }

        return $warning;
    }
}
