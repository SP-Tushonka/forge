<?php

declare(strict_types=1);

namespace App\Actions\Staff;

use App\Enums\TrackingEventType;
use App\Exceptions\StaffActionException;
use App\Facades\Track;
use App\Models\Ban;
use App\Models\User;
use App\Notifications\UserBannedNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class ChangeBan
{
    public const string KEEP = 'keep';

    /**
     * Change the ban in force. Any new length counts from now, not from when the ban started.
     */
    public function execute(User $staff, User $target, string $duration, string $banReason, string $changeReason): Ban
    {
        Gate::forUser($staff)->authorize('ban', $target);

        /** @var array{0: Ban, 1: string} $result */
        $result = DB::transaction(function () use ($staff, $target, $duration, $banReason): array {
            $locked = User::query()->whereKey($target->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($staff)->authorize('ban', $locked);

            $ban = $locked->banInForce() ?? throw StaffActionException::because('This ban has already ended.');
            $was = $this->describeEnd($ban);

            $ban->update([
                'comment' => $banReason,
                'expired_at' => $duration === self::KEEP ? $ban->expired_at : BanUser::expiryFor($duration),
                'metas' => [...($ban->metas ?? []), 'changed' => true],
            ]);

            // A second ban, such as one a warning went on top of, would outlast a shortened one.
            $locked->bans()
                ->whereKeyNot($ban->id)
                ->where(fn (Builder $query): Builder => $query->whereNull('expired_at')->orWhere('expired_at', '>', now()))
                ->get()
                ->each(fn (Ban $other) => $other->delete());

            return [$ban, $was];
        });

        [$ban, $was] = $result;

        // BanObserver forgot the cache inside the transaction, so a concurrent read may have cached the pre-commit state.
        Cache::forget(User::banStateCacheKey($target->id));
        $target->unsetRelation('bans');

        $target->notify(UserBannedNotification::forChange($ban));

        $now = $this->describeEnd($ban);
        $reason = $was === $now ? $changeReason : sprintf('%s (was: %s, now: %s)', $changeReason, $was, $now);

        Track::eventSync(TrackingEventType::USER_BAN_CHANGE, $target, isModerationAction: true, reason: $reason);

        return $ban;
    }

    private function describeEnd(Ban $ban): string
    {
        return $ban->expired_at === null ? 'permanent' : 'ends '.$ban->expired_at->format('F j, Y \a\t g:i A T');
    }
}
