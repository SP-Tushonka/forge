<?php

declare(strict_types=1);

namespace App\Actions\DiscordThreads;

use App\Enums\ModDiscordThreadDecision;
use App\Enums\ModDiscordThreadStatus;
use App\Enums\TrackingEventType;
use App\Facades\Track;
use App\Models\DiscordThread;
use App\Models\Mod;
use App\Models\ModDiscordThread;
use App\Models\User;
use App\Notifications\ModDiscordThreadDecisionNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ReviewModDiscordThread
{
    public function execute(User $moderator, ModDiscordThread $request, ModDiscordThreadDecision $decision, ?string $reason): void
    {
        $reason = $reason === null ? null : mb_trim($reason);

        if ($decision !== ModDiscordThreadDecision::Approve) {
            throw_if($reason === null || $reason === '', ValidationException::withMessages(['reason' => __('A reason is required.')]));
            throw_if(mb_strlen($reason) > 1000, ValidationException::withMessages(['reason' => __('The reason may not be longer than 1000 characters.')]));
        }

        $status = match ($decision) {
            ModDiscordThreadDecision::Approve => ModDiscordThreadStatus::Approved,
            ModDiscordThreadDecision::Deny => ModDiscordThreadStatus::Denied,
            ModDiscordThreadDecision::Revoke => ModDiscordThreadStatus::Revoked,
        };

        $mod = DB::transaction(function () use ($moderator, $request, $decision, $status, $reason): Mod {
            $mod = Mod::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($request->mod_id);

            $current = ModDiscordThread::query()->find($request->id);

            $expected = $decision === ModDiscordThreadDecision::Revoke ? ModDiscordThreadStatus::Approved : ModDiscordThreadStatus::Pending;

            throw_if(
                ! $current instanceof ModDiscordThread || $current->status !== $expected,
                ValidationException::withMessages(['request' => __('This request was already handled.')]),
            );

            if ($decision === ModDiscordThreadDecision::Approve) {
                throw_if(
                    ! DiscordThread::query()->whereKey($current->discord_thread_id)->exists(),
                    ValidationException::withMessages(['request' => __('That thread no longer exists in Discord.')]),
                );

                ModDiscordThread::query()
                    ->where('mod_id', $mod->id)
                    ->where('status', ModDiscordThreadStatus::Approved)
                    ->update(['status' => ModDiscordThreadStatus::Removed]);
            }

            $current->update([
                'status' => $status,
                'reviewed_by_user_id' => $moderator->id,
                'reviewed_at' => now(),
                'reason' => $reason,
            ]);

            return $mod;
        });

        $request->refresh();

        Track::eventSync(
            match ($decision) {
                ModDiscordThreadDecision::Approve => TrackingEventType::DISCORD_THREAD_APPROVED,
                ModDiscordThreadDecision::Deny => TrackingEventType::DISCORD_THREAD_DENIED,
                ModDiscordThreadDecision::Revoke => TrackingEventType::DISCORD_THREAD_REVOKED,
            },
            $mod,
            ['discord_thread_id' => (string) $request->discord_thread_id],
            isModerationAction: true,
            reason: $reason,
        );

        $mod->owner?->notify(new ModDiscordThreadDecisionNotification($status, $mod->name, route('mod.edit', $mod->id), $reason));
    }
}
