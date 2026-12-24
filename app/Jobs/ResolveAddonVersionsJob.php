<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\AddonVersion;
use App\Models\Scopes\PublishedScope;
use App\Services\AddonVersionService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Timeout(60)]
#[Backoff([1, 5, 10])]
#[Tries(3)]
final class ResolveAddonVersionsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * Resolve the mod versions for each of the addon versions.
     */
    public function handle(AddonVersionService $addonVersionService): void
    {
        // Unscoped, because the queue has no signed-in user: an unpublished addon would load as null and lose its
        // compatibility list, and unpublished or held versions would be skipped.
        AddonVersion::query()
            ->withoutGlobalScope(PublishedScope::class)
            ->with(['addon' => fn (Relation $query): Relation => $query->withoutGlobalScope(PublishedScope::class)])
            ->chunk(100, function (Collection $addonVersions) use ($addonVersionService): void {
                foreach ($addonVersions as $addonVersion) {
                    $addonVersionService->resolve($addonVersion);
                }
            });
    }

    /**
     * Handle a job failure.
     */
    public function failed(?Throwable $exception): void
    {
        Log::error('ResolveAddonVersionsJob failed', [
            'error' => $exception?->getMessage(),
        ]);
    }
}
