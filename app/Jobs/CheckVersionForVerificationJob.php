<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\VerificationStatus;
use App\Enums\VerificationTrigger;
use App\Models\AddonVersion;
use App\Models\ModVersionBuild;
use App\Models\VerificationResult;
use App\Services\ModVersionBuildService;
use App\Services\Verification\ChangeDetectionService;
use App\Support\DataTransferObjects\ChangeDetectionResult;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Checks a single build or addon version's download link via a HEAD request and queues verification when the file has
 * changed or the latest completed verification ran under an older checks version. Dispatched in bulk by
 * VerificationSweepJob and processed concurrently by Horizon.
 */
#[Timeout(60)]
#[Backoff([5, 10])]
#[Tries(2)]
final class CheckVersionForVerificationJob implements ShouldQueue
{
    use Queueable;

    /**
     * @param  class-string<ModVersionBuild>|class-string<AddonVersion>  $modelClass
     */
    public function __construct(
        public string $modelClass,
        public int $versionId,
    ) {}

    public function handle(ChangeDetectionService $changeDetectionService): void
    {
        $version = ($this->modelClass)::query()->find($this->versionId);

        // Payloads queued before builds existed name ModVersion; the next sweep checks that version's builds instead.
        if (! $version instanceof ModVersionBuild && ! $version instanceof AddonVersion) {
            return;
        }

        if ($version instanceof ModVersionBuild && ! $version->isEligibleForVerification()) {
            return;
        }

        $result = $changeDetectionService->check($version);

        if ($result->unreachable) {
            return;
        }

        $this->updateFingerprintIfChanged($version, $result);

        if ($result->changed) {
            VerificationResult::dispatchFor($version, VerificationTrigger::ChangeDetected);

            return;
        }

        if ($this->hasOutdatedChecksVersion($version)) {
            VerificationResult::dispatchFor($version, VerificationTrigger::ChecksUpdated);
        }
    }

    /**
     * Handle a job failure.
     */
    public function failed(?Throwable $exception): void
    {
        Log::warning('CheckVersionForVerificationJob failed', [
            'model' => $this->modelClass,
            'version_id' => $this->versionId,
            'error' => $exception?->getMessage(),
        ]);
    }

    /**
     * Only update fingerprint columns when values have actually changed. The default build's fingerprint is mirrored
     * onto its version.
     */
    private function updateFingerprintIfChanged(ModVersionBuild|AddonVersion $version, ChangeDetectionResult $result): void
    {
        $updates = [];

        if ($result->contentLength !== null && $result->contentLength !== $version->content_length) {
            $updates['content_length'] = $result->contentLength;
        }

        if ($result->etag !== null && $result->etag !== $version->etag) {
            $updates['etag'] = $result->etag;
        }

        if ($result->lastModified !== null && $result->lastModified !== $version->last_modified_header) {
            $updates['last_modified_header'] = $result->lastModified;
        }

        if ($updates === []) {
            return;
        }

        $version->updateQuietly($updates);

        if ($version instanceof ModVersionBuild) {
            resolve(ModVersionBuildService::class)->syncLegacyColumns($version->modVersion);
        }
    }

    /**
     * Whether the version's latest completed verification result was produced under an older checks version.
     */
    private function hasOutdatedChecksVersion(ModVersionBuild|AddonVersion $version): bool
    {
        $checksVersion = $version->verificationResults()
            ->whereIn('status', [VerificationStatus::Passed, VerificationStatus::Failed, VerificationStatus::Error])
            ->latest('id')
            ->value('checks_version');

        return is_string($checksVersion) && $checksVersion !== RunVerificationJob::LATEST_CHECKS_VERSION;
    }
}
