<?php

declare(strict_types=1);

use App\Enums\SiteStatsFigure;
use App\Enums\StatsSubject;
use App\Models\SiteDailyStat;
use App\Support\Stats\SiteStatsWriter;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 12:00:00', 'UTC'));
    $this->day = CarbonImmutable::parse('2026-12-23', 'UTC');
    $this->olderDay = CarbonImmutable::parse('2026-12-22', 'UTC');
    $this->write = fn (array $figures, StatsSubject $kind = StatsSubject::Mod, ?CarbonImmutable $day = null): bool => (new SiteStatsWriter)->write(
        $kind,
        $day ?? $this->day,
        [...array_fill_keys(array_column(SiteStatsFigure::cases(), 'value'), []), ...$figures],
    );
    $this->stored = fn (string $figure): array => SiteDailyStat::query()->where($figure, '>', 0)->orderBy('spt_line')->pluck($figure, 'spt_line')->all();
});

it('keeps the stored figure when a recount is lower', function (): void {
    ($this->write)(['downloads' => [4001 => 10]]);

    expect(($this->write)(['downloads' => [4001 => 7]]))->toBeFalse()
        ->and(($this->write)(['downloads' => []]))->toBeFalse()
        ->and(($this->write)(['downloads' => [4001 => 5, 5000 => 4]]))->toBeFalse()
        ->and(($this->stored)('downloads'))->toBe([4001 => 10]);
});

it('accepts a recount of today or yesterday that is equal or higher', function (string $date): void {
    $day = CarbonImmutable::parse($date, 'UTC');
    ($this->write)(['downloads' => [4001 => 10], 'views' => [4001 => 100]], day: $day);

    expect(($this->write)(['downloads' => [4001 => 6, 5000 => 4], 'views' => [5000 => 100]], day: $day))->toBeTrue()
        ->and(($this->stored)('downloads'))->toBe([4001 => 6, 5000 => 4])
        ->and(($this->stored)('views'))->toBe([5000 => 100])
        ->and(($this->write)(['downloads' => [4001 => 5, 5000 => 8], 'views' => [5000 => 101]], day: $day))->toBeTrue()
        ->and(($this->stored)('downloads'))->toBe([4001 => 5, 5000 => 8])
        ->and(($this->stored)('views'))->toBe([5000 => 101]);
})->with([
    'today' => '2026-12-24',
    'yesterday' => '2026-12-23',
]);

it('keeps the split of an older day unless the total is higher', function (): void {
    ($this->write)(['downloads' => [4001 => 10]], day: $this->olderDay);

    expect(($this->write)(['downloads' => [4001 => 6, 5000 => 4]], day: $this->olderDay))->toBeFalse()
        ->and(($this->stored)('downloads'))->toBe([4001 => 10])
        ->and(($this->write)(['downloads' => [4001 => 6, 5000 => 5]], day: $this->olderDay))->toBeTrue()
        ->and(($this->stored)('downloads'))->toBe([4001 => 6, 5000 => 5]);
});

it('settles a day at the end of the next UTC day', function (): void {
    ($this->write)(['downloads' => [4001 => 10]]);

    $this->travelTo(CarbonImmutable::parse('2026-12-24 23:59:59', 'UTC'));
    expect(($this->write)(['downloads' => [5000 => 10]]))->toBeTrue();

    $this->travelTo(CarbonImmutable::parse('2026-12-25 00:00:00', 'UTC'));
    expect(($this->write)(['downloads' => [4001 => 10]]))->toBeFalse()
        ->and(($this->stored)('downloads'))->toBe([5000 => 10]);
});

it('ignores small rises in the views of an older day', function (): void {
    expect(($this->write)(['views' => [4001 => 100]], day: $this->olderDay))->toBeTrue()
        ->and(($this->write)(['views' => [5000 => 125]], day: $this->olderDay))->toBeFalse()
        ->and(($this->stored)('views'))->toBe([4001 => 100])
        ->and(($this->write)(['views' => [5000 => 126]], day: $this->olderDay))->toBeTrue()
        ->and(($this->stored)('views'))->toBe([5000 => 126]);
});

it('writes a higher files_without_size on an older day when bytes are equal', function (): void {
    expect(($this->write)(['files_without_size' => [4001 => 3]], day: $this->olderDay))->toBeTrue()
        ->and(($this->write)(['files_without_size' => [4001 => 4]], day: $this->olderDay))->toBeTrue()
        ->and(($this->write)(['files_without_size' => [4001 => 2]], day: $this->olderDay))->toBeFalse()
        ->and(($this->write)(['files_without_size' => [5000 => 4]], day: $this->olderDay))->toBeFalse()
        ->and(($this->stored)('files_without_size'))->toBe([4001 => 4]);
});

it('lets files_without_size follow bytes on an older day', function (): void {
    ($this->write)(['bytes' => [4001 => 100], 'files_without_size' => [4001 => 3]], day: $this->olderDay);

    expect(($this->write)(['bytes' => [4001 => 90], 'files_without_size' => [4001 => 5]], day: $this->olderDay))->toBeFalse()
        ->and(($this->write)(['bytes' => [4001 => 140], 'files_without_size' => [4001 => 2]], day: $this->olderDay))->toBeTrue()
        ->and(SiteDailyStat::query()->sole()->only(['bytes', 'files_without_size']))->toBe(['bytes' => 140, 'files_without_size' => 2]);
});

it('decides each figure on its own', function (): void {
    ($this->write)(['downloads' => [4001 => 10], 'views' => [4001 => 20], 'new_items' => [4001 => 2], 'updates' => [4001 => 3]]);

    expect(($this->write)(['downloads' => [4001 => 7], 'views' => [4001 => 30], 'new_items' => [4001 => 1], 'updates' => [4001 => 4]]))->toBeTrue()
        ->and(SiteDailyStat::query()->sole()->only(['downloads', 'views', 'new_items', 'updates']))
        ->toBe(['downloads' => 10, 'views' => 30, 'new_items' => 2, 'updates' => 4]);
});

it('writes files_without_size together with bytes', function (): void {
    ($this->write)(['bytes' => [4001 => 100], 'files_without_size' => [4001 => 3]]);

    expect(($this->write)(['bytes' => [4001 => 90], 'files_without_size' => [4001 => 5]]))->toBeFalse()
        ->and(SiteDailyStat::query()->sole()->only(['bytes', 'files_without_size']))->toBe(['bytes' => 100, 'files_without_size' => 3])
        ->and(($this->write)(['bytes' => [4001 => 140], 'files_without_size' => [4001 => 2]]))->toBeTrue()
        ->and(SiteDailyStat::query()->sole()->only(['bytes', 'files_without_size']))->toBe(['bytes' => 140, 'files_without_size' => 2])
        ->and(($this->write)(['bytes' => [4001 => 140], 'files_without_size' => [4001 => 1]]))->toBeTrue()
        ->and(($this->stored)('files_without_size'))->toBe([4001 => 1]);
});

it('zeroes a line that is no longer mentioned', function (): void {
    ($this->write)(['downloads' => [4001 => 5], 'views' => [4001 => 3]]);

    ($this->write)(['downloads' => [5000 => 5], 'views' => [4001 => 3]]);

    expect(($this->stored)('downloads'))->toBe([5000 => 5])
        ->and(($this->stored)('views'))->toBe([4001 => 3]);
});

it('deletes a line once all its figures are zero', function (): void {
    ($this->write)(['downloads' => [4001 => 5], 'views' => [4001 => 3]]);

    expect(($this->write)(['downloads' => [5000 => 5], 'views' => [5000 => 3]]))->toBeTrue()
        ->and(SiteDailyStat::query()->sole()->only(['spt_line', 'downloads', 'views']))->toBe(['spt_line' => 5000, 'downloads' => 5, 'views' => 3]);
});

it('returns false and touches nothing when nothing changed', function (): void {
    ($this->write)(['downloads' => [4001 => 5, 5000 => 2], 'bytes' => [4001 => 100]]);
    $this->travel(15)->minutes();

    expect(($this->write)(['downloads' => [5000 => 2, 4001 => 5], 'bytes' => [4001 => 100]]))->toBeFalse()
        ->and(($this->write)(['downloads' => [4001 => 5, 5000 => 3], 'bytes' => [4001 => 100]]))->toBeTrue();

    $rows = SiteDailyStat::all()->keyBy('spt_line');
    expect($rows[4001]->updated_at?->toDateTimeString())->toBe('2026-12-24 12:00:00')
        ->and($rows[5000]->updated_at?->toDateTimeString())->toBe('2026-12-24 12:15:00');
});

it('leaves the other kind and other days alone', function (): void {
    ($this->write)(['downloads' => [4001 => 5]]);
    ($this->write)(['downloads' => [4001 => 9]], day: $this->olderDay);

    ($this->write)(['downloads' => [5000 => 7]], StatsSubject::Addon);

    expect(SiteDailyStat::query()->orderBy('id')->get()->map->only(['date', 'kind', 'spt_line', 'downloads'])->all())->toBe([
        ['date' => '2026-12-23', 'kind' => StatsSubject::Mod, 'spt_line' => 4001, 'downloads' => 5],
        ['date' => '2026-12-22', 'kind' => StatsSubject::Mod, 'spt_line' => 4001, 'downloads' => 9],
        ['date' => '2026-12-23', 'kind' => StatsSubject::Addon, 'spt_line' => 5000, 'downloads' => 7],
    ]);
});
