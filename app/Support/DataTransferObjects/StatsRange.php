<?php

declare(strict_types=1);

namespace App\Support\DataTransferObjects;

use App\Enums\StatsGrain;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The period a stats page shows: a run of UTC days ending today (today counts as a partial day), bucketed by day, ISO
 * week or month. Values from the URL are sanitized here, so a hand-edited query string can't break the page.
 */
final readonly class StatsRange
{
    /**
     * @var list<int>
     */
    public const array ALLOWED_DAYS = [7, 30, 90, 120];

    /**
     * @var list<string>
     */
    public const array SITE_RANGES = ['7', '30', '90', '120', '365', 'all'];

    public const int DEFAULT_DAYS = 30;

    public const int LABEL_YEAR_ABOVE_DAYS = 120;

    private function __construct(
        public int $days,
        public StatsGrain $grain,
        public CarbonImmutable $today,
        private bool $isAll = false,
    ) {}

    public static function make(mixed $days, mixed $grain, ?CarbonImmutable $today = null): self
    {
        $days = is_numeric($days) && in_array((int) $days, self::ALLOWED_DAYS, true) ? (int) $days : self::DEFAULT_DAYS;

        // A single week has nothing to bucket.
        $grain = $grain === StatsGrain::Weekly->value && $days !== 7 ? StatsGrain::Weekly : StatsGrain::Daily;

        return new self($days, $grain, self::utcDay($today ?? CarbonImmutable::now('UTC')));
    }

    /**
     * The ranges of the site-wide page, which go further back than make() and can group by month.
     *
     * @param  CarbonImmutable  $firstDay  Where the All range starts.
     */
    public static function forSite(mixed $range, mixed $grain, CarbonImmutable $firstDay, ?CarbonImmutable $today = null): self
    {
        $range = (is_string($range) || is_int($range)) && in_array((string) $range, self::SITE_RANGES, true)
            ? (string) $range
            : (string) self::DEFAULT_DAYS;
        $today = self::utcDay($today ?? CarbonImmutable::now('UTC'));
        $isAll = $range === 'all';
        // A first day after today (nothing stored yet) still gives today.
        $days = $isAll ? max(1, (int) self::utcDay($firstDay)->diffInDays($today) + 1) : (int) $range;

        $grains = self::siteGrains($range);
        $grain = is_string($grain) ? StatsGrain::tryFrom($grain) : null;

        return new self($days, in_array($grain, $grains, true) ? $grain : $grains[0], $today, $isAll);
    }

    /**
     * @return list<StatsGrain> The default comes first.
     */
    public static function siteGrains(string $range): array
    {
        return match ($range) {
            '7' => [StatsGrain::Daily],
            '90', '120' => [StatsGrain::Daily, StatsGrain::Weekly, StatsGrain::Monthly],
            '365' => [StatsGrain::Weekly, StatsGrain::Monthly],
            'all' => [StatsGrain::Monthly, StatsGrain::Weekly],
            default => [StatsGrain::Daily, StatsGrain::Weekly],
        };
    }

    public function hasPrevious(): bool
    {
        return ! $this->isAll;
    }

    /**
     * The same range grouped by day, cut to its last $days days when it is longer.
     */
    public function limitedTo(int $days): self
    {
        return $this->days > $days
            ? new self($days, StatsGrain::Daily, $this->today)
            : new self($this->days, StatsGrain::Daily, $this->today, $this->isAll);
    }

    public function start(): CarbonImmutable
    {
        return $this->today->subDays($this->days - 1);
    }

    public function end(): CarbonImmutable
    {
        return $this->today;
    }

    /**
     * The complete days in the range. Today is excluded so a half-finished day never reads as a drop.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function currentWindow(): array
    {
        return [$this->start(), $this->today->subDay()];
    }

    /**
     * The same number of complete days immediately before the range.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function previousWindow(): array
    {
        return [$this->start()->subDays($this->days - 1), $this->start()->subDay()];
    }

    /**
     * @return list<array{key: string, label: string, start: CarbonImmutable, end: CarbonImmutable, partial: bool}>
     */
    public function buckets(): array
    {
        $buckets = [];

        for ($period = $this->periodStart($this->start()); $period->lte($this->today); $period = $next) {
            $next = match ($this->grain) {
                StatsGrain::Daily => $period->addDay(),
                StatsGrain::Weekly => $period->addWeek(),
                StatsGrain::Monthly => $period->addMonth(),
            };
            $periodEnd = $next->subDay();
            $start = $period->max($this->start());
            $end = $periodEnd->min($this->today);
            $partial = ! $start->equalTo($period) || ! $end->equalTo($periodEnd) || $end->equalTo($this->today);
            $buckets[] = [
                'key' => $period->toDateString(),
                'label' => $this->label($period, $partial),
                'start' => $start,
                'end' => $end,
                'partial' => $partial,
            ];
        }

        return $buckets;
    }

    public function bucketKey(CarbonInterface $date): string
    {
        return $this->periodStart(self::utcDay($date))->toDateString();
    }

    public function cacheKey(): string
    {
        return sprintf('%s%d:%s:%s', $this->isAll ? 'all-' : '', $this->days, $this->grain->value, $this->today->toDateString());
    }

    private static function utcDay(CarbonInterface $date): CarbonImmutable
    {
        return CarbonImmutable::instance($date)->utc()->startOfDay();
    }

    private function periodStart(CarbonImmutable $day): CarbonImmutable
    {
        return match ($this->grain) {
            StatsGrain::Daily => $day,
            StatsGrain::Weekly => $day->startOfWeek(CarbonInterface::MONDAY),
            StatsGrain::Monthly => $day->startOfMonth(),
        };
    }

    private function label(CarbonImmutable $period, bool $partial): string
    {
        $date = $period->format($this->days > self::LABEL_YEAR_ABOVE_DAYS ? 'M j, Y' : 'M j');

        return match ($this->grain) {
            StatsGrain::Daily => $date.($partial ? ' (so far)' : ''),
            StatsGrain::Weekly => 'Week of '.$date.($partial ? ' (partial)' : ''),
            StatsGrain::Monthly => $period->format('M Y').($partial ? ' (partial)' : ''),
        };
    }
}
