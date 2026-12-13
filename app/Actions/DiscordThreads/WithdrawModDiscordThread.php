<?php

declare(strict_types=1);

namespace App\Actions\DiscordThreads;

use App\Enums\ModDiscordThreadStatus;
use App\Models\Mod;
use App\Models\ModDiscordThread;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class WithdrawModDiscordThread
{
    public function execute(ModDiscordThread $request): void
    {
        DB::transaction(function () use ($request): void {
            Mod::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($request->mod_id);

            $current = ModDiscordThread::query()->find($request->id);

            throw_if(
                ! $current instanceof ModDiscordThread
                    || ! in_array($current->status, [ModDiscordThreadStatus::Pending, ModDiscordThreadStatus::Approved], true),
                ValidationException::withMessages(['request' => __('This request was already handled.')]),
            );

            $current->update(['status' => ModDiscordThreadStatus::Withdrawn]);
        });
    }
}
