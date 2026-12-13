<?php

declare(strict_types=1);

namespace App\Actions\DiscordThreads;

use App\Enums\ModDiscordThreadStatus;
use App\Models\DiscordThread;
use App\Models\Mod;
use App\Models\ModDiscordThread;
use App\Models\User;
use App\Support\Discord\Snowflake;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RequestModDiscordThread
{
    public function execute(User $owner, Mod $mod, string $threadId): ModDiscordThread
    {
        $id = Snowflake::parse($threadId);

        throw_if($id === null, ValidationException::withMessages(['threadId' => __('Choose a thread from the list.')]));

        return DB::transaction(function () use ($owner, $mod, $id): ModDiscordThread {
            // MySQL has no partial unique index for "one pending, one approved", so the mod row is the lock.
            $locked = Mod::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($mod->id);

            throw_if(
                $locked->owner_id !== $owner->id,
                ValidationException::withMessages(['threadId' => __('You no longer own this mod.')]),
            );

            $thread = DiscordThread::query()->find($id);

            throw_if(
                ! $thread instanceof DiscordThread || $thread->locked,
                ValidationException::withMessages(['threadId' => __('That thread is not available.')]),
            );

            $existing = ModDiscordThread::query()
                ->where('mod_id', $mod->id)
                ->whereIn('status', [ModDiscordThreadStatus::Pending, ModDiscordThreadStatus::Approved])
                ->get();

            throw_if(
                $existing->contains('status', ModDiscordThreadStatus::Pending),
                ValidationException::withMessages(['threadId' => __('This mod already has a request waiting for review.')]),
            );

            throw_if(
                $existing->contains('discord_thread_id', $id),
                ValidationException::withMessages(['threadId' => __('That thread is already shown on this mod.')]),
            );

            return ModDiscordThread::query()->create([
                'mod_id' => $mod->id,
                'discord_thread_id' => $id,
                'status' => ModDiscordThreadStatus::Pending,
                'requested_by_user_id' => $owner->id,
            ]);
        });
    }
}
