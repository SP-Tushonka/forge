<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\AddonVersion;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\Scopes\PublishedScope;
use App\Services\Verification\BuildHoldService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Settles the enabled held builds and addon versions, so none stays hidden because a check was missed or couldn't finish.
 * Also repairs versions whose held_at disagrees with their enabled builds, which a stale save can leave behind.
 */
#[Timeout(120)]
#[Tries(1)]
#[UniqueFor(3600)]
final class RetryHeldVerificationsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public function handle(BuildHoldService $buildHoldService): void
    {
        ModVersion::query()
            ->withoutGlobalScope(PublishedScope::class)
            ->select('id')
            ->where(fn (Builder $query): Builder => $query
                // Marked held although a build is public.
                ->where(fn (Builder $query): Builder => $query
                    ->whereNotNull('held_at')
                    ->whereHas('builds', fn (Builder $query): Builder => $query->available()))
                // Not marked held although every enabled build is.
                ->orWhere(fn (Builder $query): Builder => $query
                    ->whereNull('held_at')
                    ->whereHas('builds', fn (Builder $query): Builder => $query->where('disabled', false)->whereNotNull('held_at'))
                    ->whereDoesntHave('builds', fn (Builder $query): Builder => $query->available())))
            ->eachById(function (ModVersion $version) use ($buildHoldService): void {
                rescue(fn () => $buildHoldService->repairVersion($version));
            }, 200);

        $settle = function (ModVersionBuild|AddonVersion $target) use ($buildHoldService): void {
            rescue(fn () => $buildHoldService->settleHeld($target));
        };

        ModVersionBuild::query()
            ->whereNotNull('held_at')
            ->where('disabled', false)
            ->where('link', '!=', '')
            ->whereHas('modVersion', fn (Builder $query): Builder => $query->where('disabled', false))
            ->eachById($settle, 200);

        AddonVersion::query()
            ->withoutGlobalScope(PublishedScope::class)
            ->whereNotNull('held_at')
            ->where('disabled', false)
            ->where('link', '!=', '')
            ->eachById($settle, 200);
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('RetryHeldVerificationsJob failed', [
            'error' => $exception?->getMessage(),
        ]);
    }
}
