<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\VerificationCheckStatus;
use App\Enums\VerificationCheckType;
use App\Enums\VerificationStatus;
use App\Enums\VerificationTrigger;
use App\Jobs\RunVerificationJob;
use App\Models\Scopes\PublishedScope;
use App\Observers\VerificationResultObserver;
use App\Support\DataTransferObjects\VerificationCheck;
use Carbon\CarbonImmutable;
use Database\Factories\VerificationResultFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Override;

/**
 * @property int $id
 * @property string $verifiable_type
 * @property int $verifiable_id
 * @property int|null $mod_version_build_id
 * @property VerificationStatus $status
 * @property VerificationTrigger $trigger
 * @property string $download_url
 * @property bool|null $download_ok
 * @property int|null $downloaded_size
 * @property string|null $downloaded_sha256
 * @property bool|null $archive_ok
 * @property array<int, string>|null $file_tree
 * @property array<int, array<string, mixed>>|null $checks
 * @property string|null $checks_version
 * @property array<string, mixed>|null $details
 * @property string|null $failure_reason
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Model $verifiable
 * @property-read ModVersionBuild|null $build
 */
#[ObservedBy([VerificationResultObserver::class])]
#[Table(name: 'verification_results')]
final class VerificationResult extends Model
{
    /** @use HasFactory<VerificationResultFactory> */
    use HasFactory;

    /**
     * Create a pending verification result and dispatch the verification job.
     * Skips dispatch for builds that are not eligible for verification, and when an active (non-stale) pending or
     * running verification already exists for the target. A build's run is recorded against its version plus the build
     * id, so old code reading `verifiable` keeps working.
     *
     * Background re-checks of live targets wait on their own queue, and so do repeated retries of a held one. A check of
     * a held target, or any check that isn't a background one, first replaces the waiting ones it makes pointless; their
     * queued jobs disappear with the rows.
     */
    public static function dispatchFor(ModVersionBuild|AddonVersion $target, VerificationTrigger $trigger): ?self
    {
        $build = $target instanceof ModVersionBuild ? $target : null;

        if ($build instanceof ModVersionBuild && ! $build->isEligibleForVerification()) {
            return null;
        }

        $results = fn (): Builder => self::query()
            ->when(
                $build instanceof ModVersionBuild,
                fn (Builder $query): Builder => $query->where('mod_version_build_id', $target->id),
                fn (Builder $query): Builder => $query->where('verifiable_type', AddonVersion::class)->where('verifiable_id', $target->id),
            );

        $replacesWaiting = ! $trigger->isBackground() || $target->isHeld();

        // A file that times out every hour must not keep taking the main queue's worker from new uploads.
        $background = ! $replacesWaiting || ($trigger === VerificationTrigger::Retry && self::retryErroredSinceHold($target));

        if ($replacesWaiting) {
            // One statement, so a check that starts right now is never deleted. It fires no model events; the new row's
            // own event refreshes the same pages.
            $results()
                ->where('status', VerificationStatus::Pending)
                ->where(fn (Builder $query): Builder => $query
                    ->where('download_url', '!=', $target->link)
                    // A held target's own retry is waiting already, so the next retry leaves it where it is.
                    ->unless($trigger->isBackground(), fn (Builder $query): Builder => $query->orWhereIn('trigger', VerificationTrigger::background())))
                ->delete();
        }

        $hasActive = $results()
            ->where(function (Builder $query): void {
                $query
                    ->where(function (Builder $query): void {
                        $query->where('status', VerificationStatus::Pending)
                            ->where('updated_at', '>=', now()->subMinutes(config()->integer('verification.stale.pending_minutes', 1440)));
                    })
                    ->orWhere(function (Builder $query): void {
                        $query->where('status', VerificationStatus::Running)
                            ->where('updated_at', '>=', now()->subMinutes(config()->integer('verification.stale.running_minutes', 90)));
                    });
            })
            ->exists();

        if ($hasActive) {
            return null;
        }

        $result = self::query()->create([
            'verifiable_type' => $build instanceof ModVersionBuild ? ModVersion::class : $target::class,
            'verifiable_id' => $build instanceof ModVersionBuild ? $build->mod_version_id : $target->id,
            'mod_version_build_id' => $build?->id,
            'status' => VerificationStatus::Pending,
            'trigger' => $trigger,
            'download_url' => $target->link,
        ]);

        dispatch(new RunVerificationJob($result))
            ->onConnection(config()->string('verification.connection', 'redis-verification'))
            ->onQueue($background
                ? config()->string('verification.background_queue', 'verification-background')
                : config()->string('verification.queue', 'verification'))
            ->afterCommit();

        return $result;
    }

    /**
     * The polymorphic relationship to the parent model (ModVersion or AddonVersion). Unscoped because the queue worker
     * has no authenticated user, and a run belongs to its version whatever its publish state.
     *
     * @return MorphTo<Model, $this>
     */
    public function verifiable(): MorphTo
    {
        return $this->morphTo()->withoutGlobalScope(PublishedScope::class);
    }

    /**
     * The build this run verified, when the run was started for one.
     *
     * @return BelongsTo<ModVersionBuild, $this>
     */
    public function build(): BelongsTo
    {
        return $this->belongsTo(ModVersionBuild::class, 'mod_version_build_id');
    }

    /**
     * The build or addon version this run checked, read again whatever its publish state. Null for a run without a build,
     * and once the target is gone.
     */
    public function target(): ModVersionBuild|AddonVersion|null
    {
        return match (true) {
            $this->mod_version_build_id !== null => ModVersionBuild::query()->find($this->mod_version_build_id),
            $this->verifiable_type === AddonVersion::class => AddonVersion::query()
                ->withoutGlobalScope(PublishedScope::class)
                ->find($this->verifiable_id),
            default => null,
        };
    }

    /**
     * Get the run's checks as value objects for display, led by the host-side file download check whenever a download
     * outcome was recorded. A failed run that recorded no container checks after a successful download synthesizes a
     * failed archive extraction check, so every failure renders in the same style as a normal check.
     *
     * @return list<VerificationCheck>
     */
    public function displayChecks(): array
    {
        $checks = array_values(array_map(
            VerificationCheck::fromContainer(...),
            $this->checks ?? []
        ));

        if ($checks === [] && $this->status === VerificationStatus::Failed && $this->download_ok !== false) {
            $checks = [new VerificationCheck(
                name: VerificationCheckType::ArchiveExtraction->value,
                status: VerificationCheckStatus::Failed,
                reportOnly: false,
                message: $this->failure_reason,
            )];
        }

        if ($this->download_ok === null) {
            return $checks;
        }

        return [$this->fileDownloadCheck(), ...$checks];
    }

    /**
     * The attributes that should be cast to native types.
     *
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'verifiable_id' => 'integer',
            'mod_version_build_id' => 'integer',
            'status' => VerificationStatus::class,
            'trigger' => VerificationTrigger::class,
            'download_ok' => 'boolean',
            'downloaded_size' => 'integer',
            'archive_ok' => 'boolean',
            'file_tree' => 'array',
            'checks' => 'array',
            'details' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * Whether the last finished check of a held target was a retry of this hold that couldn't finish.
     */
    private static function retryErroredSinceHold(ModVersionBuild|AddonVersion $target): bool
    {
        $latest = $target->latestCompletedVerificationResult()->first();

        return $latest?->trigger === VerificationTrigger::Retry
            && $latest->status === VerificationStatus::Error
            && $target->held_at !== null
            && $latest->completed_at?->gte($target->held_at) === true;
    }

    /**
     * Build the host-side file download check from the run's download outcome.
     */
    private function fileDownloadCheck(): VerificationCheck
    {
        $downloadFailed = $this->download_ok === false;

        return new VerificationCheck(
            name: VerificationCheckType::FileDownload->value,
            status: $downloadFailed ? VerificationCheckStatus::Failed : VerificationCheckStatus::Passed,
            reportOnly: false,
            message: $downloadFailed ? $this->failure_reason : null,
        );
    }
}
