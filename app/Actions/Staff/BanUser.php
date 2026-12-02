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

final class BanUser
{
    public static function expiryFor(string $duration): ?CarbonInterface
    {
        return match ($duration) {
            'permanent' => null,
            '1_hour' => now()->addHour(),
            '24_hours' => now()->addDay(),
            '7_days' => now()->addWeek(),
            '30_days' => now()->addMonth(),
            default => now()->addHour(),
        };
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
