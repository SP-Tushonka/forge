<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\StatsSource;
use App\Enums\StatsSubject;
use App\Services\CloudflareAnalyticsService;
use App\Support\DataTransferObjects\PageViews;
use App\Support\Stats\DownloadStatsCollector;
use App\Support\Stats\SiteStatsSync;
use App\Support\Stats\SiteStatsWriter;
use App\Support\Stats\StatsState;
use App\Support\Stats\StatsWriter;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reconciles one UTC day of mod and addon stats with their sources: page views from Cloudflare and downloads from
 * tracking_events. The sources are independent. Views go first because a Cloudflare failure only skips them; a downloads
 * failure throws so the job retries, and must not cost the views already written. Mods go before addons for the same
 * reason.
 */
#[Timeout(300)]
#[Tries(3)]
#[Backoff([10, 60, 300])]
#[UniqueFor(3600)]
final class SyncModStatsForDayJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * Cloudflare keeps 31 days of request analytics; older days have no views to fetch.
     */
    public const int VIEWS_MAX_AGE_DAYS = 30;

    /**
     * Days at least this old should no longer change, so a difference from the stored total is worth a warning.
     */
    private const int DRIFT_MIN_AGE_DAYS = 2;

    private const float DRIFT_THRESHOLD = 0.02;

    /**
     * Declared here, not promoted: a job queued before this property existed unserializes to the default.
     */
    public bool $addonsOnly = false;

    public function __construct(public readonly string $date) {}

    /**
     * A run that leaves mods alone, for filling in addon history. Recounting old mod days would lower them, because the
     * events of deleted accounts and versions are gone.
     */
    public static function forAddons(string $date): self
    {
        $job = new self($date);
        $job->addonsOnly = true;

        return $job;
    }

    public function uniqueId(): string
    {
        return $this->addonsOnly ? 'addons:'.$this->date : $this->date;
    }

    public function handle(
        DownloadStatsCollector $collector,
        CloudflareAnalyticsService $cloudflare,
        StatsWriter $writer,
        StatsState $state,
    ): void {
        $day = CarbonImmutable::parse($this->date, 'UTC')->startOfDay();
        $today = CarbonImmutable::now('UTC')->startOfDay();

        $subjects = $this->addonsOnly ? [StatsSubject::Addon] : [StatsSubject::Mod, StatsSubject::Addon];

        foreach ($subjects as $subject) {
            $this->syncViews($subject, $day, $today, $cloudflare, $writer, $state);
            $this->syncDownloads($subject, $day, $today, $collector, $writer, $state);
        }

        $this->syncSiteStats($subjects, $day, $state);
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('SyncModStatsForDayJob failed', [
            'date' => $this->date,
            'addons_only' => $this->addonsOnly,
            'error' => $exception?->getMessage(),
        ]);
    }

    private function syncViews(StatsSubject $subject, CarbonImmutable $day, CarbonImmutable $today, CloudflareAnalyticsService $cloudflare, StatsWriter $writer, StatsState $state): void
    {
        if ($day->lt($today->subDays(self::VIEWS_MAX_AGE_DAYS))) {
            return;
        }

        // The service has already logged why; unknown views must never be written as zero.
        $pageViews = $cloudflare->pageViews($subject, $day, $day->addDay()->min(CarbonImmutable::now('UTC')));

        if (! $pageViews instanceof PageViews) {
            return;
        }

        $views = $writer->knownOnly($subject, $pageViews->counts);
        $total = array_sum($views);

        // A sample would round every count and drop the rarely viewed items, so it only fills a missing or far too low day.
        $keepStored = $pageViews->sampled
            && $total <= $writer->storedTotal($subject, $day, StatsSource::Views) * (1 + SiteStatsWriter::SAMPLED_VIEWS_MIN_RISE);

        if (! $keepStored) {
            $this->warnOnDrift($subject, StatsSource::Views, $day, $today, $writer, $total);

            if ($writer->writeViews($subject, $day, $views)) {
                $state->bumpVersion();
            }
        }

        $this->markSynced($subject, StatsSource::Views, $state);
    }

    private function syncDownloads(StatsSubject $subject, CarbonImmutable $day, CarbonImmutable $today, DownloadStatsCollector $collector, StatsWriter $writer, StatsState $state): void
    {
        $rows = $collector->forDay($subject, $day);
        $this->warnOnDrift($subject, StatsSource::Downloads, $day, $today, $writer, array_sum(array_column($rows, 'downloads')));

        if ($writer->writeDownloads($subject, $day, $rows)) {
            $state->bumpVersion();
        }

        $this->markSynced($subject, StatsSource::Downloads, $state);
    }

    /**
     * Only logs a failure: throwing would retry the per-mod sync, which is done by now. The next sync covers the day again.
     *
     * @param  list<StatsSubject>  $subjects
     */
    private function syncSiteStats(array $subjects, CarbonImmutable $day, StatsState $state): void
    {
        try {
            if (resolve(SiteStatsSync::class)->day($day, ...$subjects)) {
                $state->bumpVersion();
            }
        } catch (Throwable $throwable) {
            Log::error('Site stats failed for a day', ['date' => $this->date, 'error' => $throwable->getMessage()]);
        }
    }

    /**
     * app:mod-stats-status reads these marks, so only mods set them: an addon backfill must not hide a stalled mod sync.
     */
    private function markSynced(StatsSubject $subject, StatsSource $source, StatsState $state): void
    {
        if ($subject === StatsSubject::Mod) {
            $state->markSynced($source);
        }
    }

    private function warnOnDrift(StatsSubject $subject, StatsSource $source, CarbonImmutable $day, CarbonImmutable $today, StatsWriter $writer, int $fresh): void
    {
        if ($day->gt($today->subDays(self::DRIFT_MIN_AGE_DAYS))) {
            return;
        }

        $stored = $writer->storedTotal($subject, $day, $source);

        if ($stored === 0 || abs($fresh - $stored) / $stored <= self::DRIFT_THRESHOLD) {
            return;
        }

        Log::warning('Stats drifted on a settled day', [
            'subject' => $subject->value,
            'date' => $day->toDateString(),
            'source' => $source->value,
            'stored' => $stored,
            'fresh' => $fresh,
        ]);
    }
}
