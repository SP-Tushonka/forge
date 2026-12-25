<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\StatsSubject;
use App\Models\SiteDailyStat;
use App\Support\Stats\SiteStatsCollector;
use App\Support\Stats\SiteStatsWriter;
use App\Support\Stats\SptLineMap;
use App\Support\Stats\StatsState;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Delete this command in the release after it has run.
 */
#[Description('Fill the site totals of past days that have none')]
#[Signature('app:backfill-site-stats')]
final class BackfillSiteStatsCommand extends Command
{
    public function handle(SiteStatsCollector $collector, SiteStatsWriter $writer, StatsState $state): int
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $pending = [];
        $skipped = 0;

        foreach (StatsSubject::cases() as $kind) {
            $days = $this->daysUpTo($kind, $today);
            $stored = SiteDailyStat::query()->where('kind', $kind)->distinct()->toBase()->pluck('date');
            $pending[$kind->value] = array_filter($days, fn (string $day): bool => $stored->doesntContain($day));
            $skipped += count($days) - count($pending[$kind->value]);
        }

        $lines = SptLineMap::load();
        $progress = $this->output->createProgressBar(array_sum(array_map(count(...), $pending)));
        $filled = 0;

        foreach (StatsSubject::cases() as $kind) {
            foreach ($pending[$kind->value] as $date) {
                $day = CarbonImmutable::parse($date, 'UTC');

                if ($writer->write($kind, $day, $collector->forDay($kind, $day, $lines))) {
                    $filled++;
                }

                $lines->forgetDays();
                $progress->advance();
            }
        }

        $progress->finish();
        $this->newLine();
        $state->bumpVersion();

        $this->info(sprintf('Filled %d days, skipped %d that already had totals.', $filled, $skipped));

        return self::SUCCESS;
    }

    /**
     * @return list<string> Every day from the first mod or addon created, unpublished ones included
     */
    private function daysUpTo(StatsSubject $kind, CarbonImmutable $today): array
    {
        $first = DB::table(new ($kind->model())()->getTable())->min('created_at');
        $days = [];

        if (is_string($first)) {
            for ($day = CarbonImmutable::parse($first, 'UTC')->startOfDay(); $day <= $today; $day = $day->addDay()) {
                $days[] = $day->toDateString();
            }
        }

        return $days;
    }
}
