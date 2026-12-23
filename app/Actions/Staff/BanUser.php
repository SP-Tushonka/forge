<?php

declare(strict_types=1);

namespace App\Actions\Staff;

use App\Enums\TrackingEventType;
use App\Facades\Track;
use App\Models\Ban;
use App\Models\User;
use App\Notifications\UserBannedNotification;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

final class BanUser
{
    public const array DURATIONS = [
        '1_hour' => '1 Hour',
        '24_hours' => '24 Hours',
        '7_days' => '7 Days',
        '14_days' => '14 Days',
        '30_days' => '30 Days',
        'permanent' => 'Permanent',
    ];

    public static function expiryFor(string $duration): ?CarbonInterface
    {
        if ($duration === 'permanent') {
            return null;
        }

        if (preg_match('/^(\d+)_(hour|day)s?$/D', $duration, $matches) !== 1) {
            throw new InvalidArgumentException(sprintf('Unknown ban duration "%s".', $duration));
        }

        $amount = (int) $matches[1];

        return $matches[2] === 'hour' ? now()->addHours($amount) : now()->addDays($amount);
    }

    public function execute(User $staff, User $target, string $duration, ?string $reason): void
    {
        Gate::forUser($staff)->authorize('ban', $target);

        $ban = $this->createBan($staff, $target, $duration, $reason);

        $this->recordAndNotify($target, $ban, $reason);
    }

    /**
     * @param  array<string, mixed>  $metas
     */
    public function createBan(User $actor, User $target, string $duration, ?string $comment, array $metas = []): Ban
    {
        $attributes = [
            'created_by_type' => User::class,
            'created_by_id' => $actor->id,
            'comment' => $comment !== '' ? $comment : null,
        ];

        if ($metas !== []) {
            $attributes['metas'] = $metas;
        }

        if ($duration !== 'permanent') {
            $attributes['expired_at'] = self::expiryFor($duration);
        }

        return $target->ban($attributes);
    }

    public function recordAndNotify(User $target, Ban $ban, ?string $logReason): void
    {
        $target->notify(new UserBannedNotification($ban));

        // USER_BAN is the moderator's action and belongs in the moderation log.
        // USER_BANNED is the counterpart record on the user and is not one.
        Track::eventSync(TrackingEventType::USER_BAN, $target, isModerationAction: true, reason: $logReason);
        Track::event(TrackingEventType::USER_BANNED, $target);
    }
}
