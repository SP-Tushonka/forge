<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\AddonVersion;
use App\Models\ModVersionBuild;
use App\Models\Scopes\PublishedScope;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Throwable;

/**
 * Dispatches individual CheckVersionForVerificationJob instances for the enabled builds of published mod versions and
 * for published addon versions.
 */
#[Timeout(120)]
#[Tries(3)]
final class VerificationSweepJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        $queue = config()->string('verification.change_detection_queue', 'verification-detection');

        $this->dispatchChecks(
            ModVersionBuild::query()
                ->where('disabled', false)
                ->where('link', '!=', '')
                ->whereHas('modVersion', fn (Builder $query): Builder => $query
                    ->whereNotNull('published_at')
                    ->where('published_at', '<=', now())
                    ->where('disabled', false)),
            ModVersionBuild::class,
            $queue,
        );

        $this->dispatchChecks(
            AddonVersion::query()
                ->withoutGlobalScope(PublishedScope::class)
                ->whereNotNull('published_at')
                ->where('published_at', '<=', now())
                ->where('disabled', false)
                ->where('link', '!=', ''),
            AddonVersion::class,
            $queue,
        );
    }

    /**
     * Handle a job failure.
     */
    public function failed(?Throwable $exception): void
    {
        Log::error('VerificationSweepJob failed', [
            'error' => $exception?->getMessage(),
        ]);
    }

    /**
     * Push a CheckVersionForVerificationJob for each version matching the query onto the queue in per-chunk bulk
     * batches.
     *
     * @param  Builder<ModVersionBuild>|Builder<AddonVersion>  $query
     * @param  class-string<ModVersionBuild>|class-string<AddonVersion>  $modelClass
     */
    private function dispatchChecks(Builder $query, string $modelClass, string $queue): void
    {
        $query->select('id')->chunkById(500, function (Collection $versions) use ($modelClass, $queue): void {
            $jobs = $versions
                ->map(fn (ModVersionBuild|AddonVersion $version): CheckVersionForVerificationJob => new CheckVersionForVerificationJob($modelClass, $version->id))
                ->all();

            Queue::bulk($jobs, '', $queue);
        });
    }
}
