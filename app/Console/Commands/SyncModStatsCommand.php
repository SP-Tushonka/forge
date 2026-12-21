<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\StatsSubject;
use App\Jobs\PruneModStatsJob;
use App\Jobs\SyncModStatsForDayJob;
use App\Models\TrackingEvent;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Description('Reconcile mod and addon stats for a range of UTC days')]
#[Signature('app:sync-mod-stats
    {--from=1 : The oldest day to sync, in days before today}
    {--to=0 : The newest day to sync, in days before today}
    {--backfill : Start from the first recorded download (bounded by the retention window) instead of --from}
    {--addons-only : Sync addons right away and leave mod stats alone, so a backfill cannot lower their history}')]
final class SyncModStatsCommand extends Command
{
    public function handle(): int
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $to = $this->daysOption('to');
        $addonsOnly = $this->option('addons-only') === true;
        $from = $this->option('backfill') === true ? $this->backfillFrom($today, $addonsOnly ? StatsSubject::Addon : StatsSubject::Mod) : $this->daysOption('from');

        if ($to > $from) {
            $this->error('--to must not be further back than --from.');

            return self::FAILURE;
        }

        for ($daysAgo = $from; $daysAgo >= $to; $daysAgo--) {
            $date = $today->subDays($daysAgo)->toDateString();

            if ($addonsOnly) {
                // Not queued: after a rollback, old code would ignore addonsOnly and recount mods.
                dispatch_sync(SyncModStatsForDayJob::forAddons($date));
            } else {
                dispatch(new SyncModStatsForDayJob($date));
            }
        }

        $this->info(sprintf($addonsOnly ? 'Synced %d day(s) of addon stats.' : 'Queued %d day(s) of stats reconciliation.', $from - $to + 1));

        return self::SUCCESS;
    }

    private function daysOption(string $name): int
    {
        $value = $this->option($name);

        return is_numeric($value) ? max(0, (int) $value) : 0;
    }

    /**
     * Days back to the first recorded download: at least Cloudflare's views window, at most the retention window.
     */
    private function backfillFrom(CarbonImmutable $today, StatsSubject $subject): int
    {
        $first = TrackingEvent::query()->where('event_name', $subject->downloadEvent()->value)->min('created_at');
        $days = is_string($first) ? (int) CarbonImmutable::parse($first, 'UTC')->startOfDay()->diffInDays($today) : 0;

        return min(max($days, SyncModStatsForDayJob::VIEWS_MAX_AGE_DAYS), PruneModStatsJob::RETENTION_DAYS);
    }
}
