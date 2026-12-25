<?php

declare(strict_types=1);

use App\Enums\StatsGrain;
use App\Support\DataTransferObjects\StatsRange;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    // A Friday; its ISO week starts on Monday 2026-09-14.
    $this->today = CarbonImmutable::parse('2026-09-18 15:30:00', 'UTC');
});

it('sanitizes values from the URL', function (): void {
    $fallback = StatsRange::make('abc', 'hourly', $this->today);
    $weekly = StatsRange::make('90', 'weekly', $this->today);
    $shortWeekly = StatsRange::make('7', 'weekly', $this->today);

    expect([$fallback->days, $fallback->grain])->toBe([30, StatsGrain::Daily])
        ->and([$weekly->days, $weekly->grain])->toBe([90, StatsGrain::Weekly])
        ->and([$shortWeekly->days, $shortWeekly->grain])->toBe([7, StatsGrain::Daily]);
});

it('covers the given number of days ending today', function (): void {
    $range = StatsRange::make(7, 'daily', $this->today);

    expect($range->start()->toDateString())->toBe('2026-09-12')
        ->and($range->end()->toDateString())->toBe('2026-09-18');
});

it('compares complete days with the same number of days before them', function (): void {
    $range = StatsRange::make(7, 'daily', $this->today);

    expect(array_map(fn (CarbonImmutable $day): string => $day->toDateString(), $range->currentWindow()))
        ->toBe(['2026-09-12', '2026-09-17'])
        ->and(array_map(fn (CarbonImmutable $day): string => $day->toDateString(), $range->previousWindow()))
        ->toBe(['2026-09-06', '2026-09-11']);
});

it('builds daily buckets with today marked as partial', function (): void {
    $buckets = StatsRange::make(7, 'daily', $this->today)->buckets();

    expect($buckets)->toHaveCount(7)
        ->and([$buckets[0]['key'], $buckets[0]['label'], $buckets[0]['partial']])->toBe(['2026-09-12', 'Sep 12', false])
        ->and([$buckets[6]['key'], $buckets[6]['label'], $buckets[6]['partial']])->toBe(['2026-09-18', 'Sep 18 (so far)', true]);
});

it('builds ISO week buckets with partial first and current weeks', function (): void {
    $buckets = StatsRange::make(30, 'weekly', $this->today)->buckets();

    expect(array_column($buckets, 'key'))->toBe(['2026-08-17', '2026-08-24', '2026-08-31', '2026-09-07', '2026-09-14'])
        ->and(array_column($buckets, 'partial'))->toBe([true, false, false, false, true])
        ->and($buckets[0]['start']->toDateString())->toBe('2026-08-20')
        ->and($buckets[0]['label'])->toBe('Week of Aug 17 (partial)')
        ->and($buckets[1]['label'])->toBe('Week of Aug 24')
        ->and($buckets[4]['end']->toDateString())->toBe('2026-09-18');
});

it('maps a date onto its bucket key', function (): void {
    $wednesday = CarbonImmutable::parse('2026-09-16 22:00:00', 'UTC');

    expect(StatsRange::make(30, 'weekly', $this->today)->bucketKey($wednesday))->toBe('2026-09-14')
        ->and(StatsRange::make(30, 'daily', $this->today)->bucketKey($wednesday))->toBe('2026-09-16');
});

it('keys caches on the days, grain and current day', function (): void {
    expect(StatsRange::make(30, 'daily', $this->today)->cacheKey())->toBe('30:daily:2026-09-18');
});

it('never gives author pages a monthly grouping', function (): void {
    expect(StatsRange::make('90', 'monthly', $this->today)->grain)->toBe(StatsGrain::Daily);
});

it('falls back to the default range and grouping', function (mixed $range, mixed $grain, int $days, StatsGrain $expected): void {
    $result = StatsRange::forSite($range, $grain, $this->today->subYears(5), $this->today);

    expect([$result->days, $result->grain])->toBe([$days, $expected]);
})->with([
    'unknown values' => ['5', 'x', 30, StatsGrain::Daily],
    'arrays' => [['90'], ['weekly'], 30, StatsGrain::Daily],
    'nulls' => [null, null, 30, StatsGrain::Daily],
    'padded and upper case' => [' 90', 'Weekly', 30, StatsGrain::Daily],
    'daily over a year' => ['365', 'daily', 365, StatsGrain::Weekly],
    'monthly over 30 days' => ['30', 'monthly', 30, StatsGrain::Daily],
    'an allowed grouping' => ['90', 'monthly', 90, StatsGrain::Monthly],
]);

it('groups All by month unless told otherwise', function (): void {
    expect(StatsRange::forSite('all', 'daily', $this->today->subYears(5), $this->today)->grain)->toBe(StatsGrain::Monthly);
});

it('covers everything from the first day for All', function (): void {
    $range = StatsRange::forSite('all', 'monthly', CarbonImmutable::parse('2020-11-28', 'UTC'), $this->today);

    expect($range->start()->toDateString())->toBe('2020-11-28')
        ->and($range->end()->toDateString())->toBe('2026-09-18')
        ->and($range->hasPrevious())->toBeFalse()
        ->and(StatsRange::forSite('30', 'daily', $this->today, $this->today)->hasPrevious())->toBeTrue();
});

it('shows only today for All when the first day is not in the past', function (int $daysAhead): void {
    $range = StatsRange::forSite('all', 'monthly', $this->today->addDays($daysAhead), $this->today);

    expect($range->days)->toBe(1)
        ->and(array_column($range->buckets(), 'key'))->toBe(['2026-09-01'])
        ->and($range->currentWindow())->toHaveCount(2)
        ->and($range->previousWindow())->toHaveCount(2)
        ->and($range->hasPrevious())->toBeFalse();
})->with([0, 3]);

it('keys All apart from a numbered range of the same length', function (): void {
    $firstDay = $this->today->subDays(29);

    expect(StatsRange::forSite('all', 'weekly', $firstDay, $this->today)->cacheKey())
        ->not->toBe(StatsRange::forSite('30', 'weekly', $firstDay, $this->today)->cacheKey());
});

it('buckets by calendar month', function (): void {
    $range = StatsRange::forSite('90', 'monthly', $this->today, $this->today);
    $buckets = $range->buckets();

    expect(array_column($buckets, 'key'))->toBe(['2026-06-01', '2026-07-01', '2026-08-01', '2026-09-01'])
        ->and(array_column($buckets, 'label'))->toBe(['Jun 2026 (partial)', 'Jul 2026', 'Aug 2026', 'Sep 2026 (partial)'])
        ->and($buckets[0]['start']->toDateString())->toBe('2026-06-21')
        ->and($buckets[2]['end']->toDateString())->toBe('2026-08-31')
        ->and($range->bucketKey(CarbonImmutable::parse('2026-09-16 22:00:00', 'UTC')))->toBe('2026-09-01');
});

it('adds the year to labels beyond 120 days', function (): void {
    $labels = fn (string $days): array => array_column(StatsRange::forSite($days, 'weekly', $this->today, $this->today)->buckets(), 'label');

    expect($labels('365'))->toContain('Week of Sep 14, 2026 (partial)')
        ->and($labels('120'))->toContain('Week of Sep 14 (partial)');
});

it('limits a range to its last days', function (): void {
    $all = StatsRange::forSite('all', 'monthly', CarbonImmutable::parse('2020-11-28', 'UTC'), $this->today)->limitedTo(240);
    $short = StatsRange::forSite('30', 'weekly', $this->today, $this->today)->limitedTo(240);

    expect([$all->days, $all->grain, $all->hasPrevious()])->toBe([240, StatsGrain::Daily, true])
        ->and($all->end()->toDateString())->toBe('2026-09-18')
        ->and($all->cacheKey())->toBe('240:daily:2026-09-18')
        ->and([$short->days, $short->grain])->toBe([30, StatsGrain::Daily]);
});
