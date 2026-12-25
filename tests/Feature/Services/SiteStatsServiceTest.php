<?php

declare(strict_types=1);

use App\Enums\StatsSubject;
use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\SiteDailyStat;
use App\Models\SptVersion;
use App\Models\User;
use App\Services\SiteStatsService;
use App\Support\DataTransferObjects\SiteStatsFilters;
use App\Support\DataTransferObjects\StatsRange;
use App\Support\Stats\StatsState;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Queue;

// With this date, 7 days start on December 18 and the period before them on December 12.
beforeEach(function (): void {
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-24 12:00:00', 'UTC'));
    $this->service = resolve(SiteStatsService::class);
    $this->mb = 1024 ** 2;
    $this->gb = 1024 ** 3;

    $this->day = fn (string $date, array $figures, int $line = 4001, StatsSubject $kind = StatsSubject::Mod): SiteDailyStat => SiteDailyStat::factory()
        ->create(['date' => $date, 'spt_line' => $line, 'kind' => $kind, ...$figures]);
    $this->report = fn (string $range = '7', ?StatsSubject $kind = null, ?int $line = null, string $grain = ''): array => $this->service
        ->report(new SiteStatsFilters($kind, $line, StatsRange::forSite($range, $grain, $this->service->firstDay($kind, $line))));
    $this->tile = fn (array $report, string $key): array => collect($report['summary'])->firstWhere('key', $key);
    $this->values = fn (array $rows, string $field): array => array_column($rows, $field, 'date');
    $this->mod = fn (?User $owner, string $createdAt): Mod => Mod::factory()->create(['owner_id' => $owner?->id, 'created_at' => $createdAt]);
    $this->version = fn (Mod $mod, string $createdAt, array $attributes = []): ModVersion => ModVersion::factory()->for($mod)
        ->create(['spt_version_constraint' => '', 'created_at' => $createdAt, ...$attributes]);
});

it('lists the lines that have figures, newest first and Legacy last', function (): void {
    foreach ([0, 3011, 5000, 4001] as $line) {
        ($this->day)('2026-12-20', ['views' => 1], $line);
    }

    ($this->day)('2026-12-21', ['views' => 1], 5000);

    expect($this->service->lines())->toBe([5000, 4001, 3011, 0]);
});

it('starts at the first day of the picked kind and line', function (?StatsSubject $kind, ?int $line, string $firstDay): void {
    ($this->day)('2026-12-20', ['views' => 1]);
    ($this->day)('2022-05-01', ['updates' => 1], 5000);
    ($this->day)('2020-11-28', ['new_items' => 1], kind: StatsSubject::Addon);

    expect($this->service->firstDay($kind, $line)->toDateTimeString())->toBe($firstDay.' 00:00:00');
})->with([
    'everything' => [null, null, '2020-11-28'],
    'mods' => [StatsSubject::Mod, null, '2022-05-01'],
    'a line' => [null, 5000, '2022-05-01'],
    'a line of mods' => [StatsSubject::Mod, 4001, '2026-12-20'],
    'nothing recorded' => [StatsSubject::Addon, 5000, '2026-12-24'],
]);

it('adds up both kinds and compares complete days', function (): void {
    ($this->day)('2026-12-12', ['new_items' => 4, 'updates' => 10, 'downloads' => 100, 'views' => 200, 'bytes' => 4 * $this->gb]);
    ($this->day)('2026-12-12', ['new_items' => 1, 'downloads' => 20, 'views' => 40], kind: StatsSubject::Addon);
    ($this->day)('2026-12-23', ['new_items' => 6, 'updates' => 15, 'downloads' => 150, 'views' => 100, 'bytes' => 6 * $this->gb]);
    ($this->day)('2026-12-23', ['new_items' => 2, 'downloads' => 30, 'views' => 20], kind: StatsSubject::Addon);
    ($this->day)('2026-12-24', ['updates' => 5, 'downloads' => 7, 'bytes' => 512 * $this->mb]);

    $report = ($this->report)();

    expect(array_column($report['summary'], 'label', 'key'))->toBe([
        'new_mods' => 'New mods',
        'new_addons' => 'New addons',
        'updates' => 'Updates',
        'downloads' => 'Downloads',
        'views' => 'Views',
        'size' => 'Size uploaded',
        'authors' => 'Active authors',
    ])
        ->and(array_column($report['summary'], 'total', 'key'))->toBe([
            'new_mods' => 6,
            'new_addons' => 2,
            'updates' => 20,
            'downloads' => 187,
            'views' => 120,
            'size' => 6_979_321_856,
            'authors' => 0,
        ])
        ->and(array_column($report['summary'], 'change', 'key'))->toBe([
            'new_mods' => ['value' => 2, 'absolute' => true],
            'new_addons' => ['value' => 1, 'absolute' => true],
            'updates' => ['value' => 50.0, 'absolute' => false],
            'downloads' => ['value' => 50.0, 'absolute' => false],
            'views' => ['value' => -50.0, 'absolute' => false],
            'size' => ['value' => 50.0, 'absolute' => false],
            'authors' => ['value' => 0, 'absolute' => true],
        ])
        ->and(($this->tile)($report, 'size'))->toMatchArray([
            'display' => '6.5 GB',
            'hint' => 'Total size of the files added in this period. Authors host these files elsewhere, so this is not space used on the Forge.',
        ])
        ->and($report['uploads']['labels'])->toBe(['updates' => 'Updates', 'new_mods' => 'New mods', 'new_addons' => 'New addons'])
        ->and(collect($report['uploads']['rows'])->firstWhere('date', '2026-12-23'))->toBe([
            'date' => '2026-12-23',
            'label' => 'Dec 23',
            'updates' => 15,
            'new_mods' => 6,
            'new_addons' => 2,
        ])
        ->and(array_sum(($this->values)($report['uploads']['rows'], 'updates')))->toBe(20)
        ->and(array_sum(($this->values)($report['traffic'], 'downloads')))->toBe(187)
        ->and(array_sum(($this->values)($report['total_size']['rows'], 'value')))->toBe(6.5);
});

it('narrows every tile and chart to one kind, and to one SPT line', function (?StatsSubject $kind, ?int $line, int $expected, array $newItems): void {
    $figures = fn (int $count): array => ['new_items' => $count, 'updates' => $count, 'downloads' => $count, 'views' => $count, 'bytes' => $count * $this->gb, 'files_without_size' => $count];
    ($this->day)('2026-12-20', $figures(1));
    ($this->day)('2026-12-20', $figures(2), 5000);
    ($this->day)('2026-12-20', $figures(4), 0);
    ($this->day)('2026-12-20', $figures(8), kind: StatsSubject::Addon);

    $report = ($this->report)(kind: $kind, line: $line);
    $totals = array_column($report['summary'], 'total', 'key');
    $uploads = collect($report['uploads']['rows'])->firstWhere('date', '2026-12-20');

    expect(array_keys($totals))->toBe([...$newItems, 'updates', 'downloads', 'views', 'size', 'authors'])
        ->and(array_sum(array_intersect_key($totals, array_flip($newItems))))->toBe($expected)
        ->and($totals)->toMatchArray(['updates' => $expected, 'downloads' => $expected, 'views' => $expected, 'size' => $expected * $this->gb])
        ->and(array_keys($report['uploads']['labels']))->toBe(['updates', ...$newItems])
        ->and(array_sum(array_intersect_key($uploads, array_flip($newItems))))->toBe($expected)
        ->and($uploads['updates'])->toBe($expected)
        ->and(($this->values)($report['traffic'], 'downloads')['2026-12-20'])->toBe($expected)
        ->and(($this->values)($report['traffic'], 'views')['2026-12-20'])->toBe($expected)
        ->and(($this->values)($report['total_size']['rows'], 'value')['2026-12-20'])->toBe((float) $expected)
        ->and($report['files_without_size'])->toBe($expected)
        ->and($report['by_line'] === null)->toBe($line !== null);
})->with([
    'everything' => [null, null, 15, ['new_mods', 'new_addons']],
    'mods' => [StatsSubject::Mod, null, 7, ['new_mods']],
    'addons' => [StatsSubject::Addon, null, 8, ['new_addons']],
    'SPT 4.1' => [null, 4001, 9, ['new_mods', 'new_addons']],
    'mods on SPT 5.0' => [StatsSubject::Mod, 5000, 2, ['new_mods']],
    'Legacy' => [null, 0, 4, ['new_mods', 'new_addons']],
]);

it('narrows typical size and active authors to one kind, and to one SPT line', function (?StatsSubject $kind, ?int $line, int $authors, array $sizes): void {
    SptVersion::factory()->create(['version' => '4.1.0', 'publish_date' => '2026-07-31 22:00:00']);
    SptVersion::factory()->create(['version' => '5.0.0', 'publish_date' => '2026-12-22 13:00:00']);
    $older = ($this->mod)(User::factory()->create(), '2026-12-20 10:00:00');
    ($this->version)($older, '2026-12-20 10:00:00', ['spt_version_constraint' => '4.1.0', 'content_length' => 10 * $this->mb]);
    $newer = ($this->mod)(User::factory()->create(), '2026-12-23 10:00:00');
    ($this->version)($newer, '2026-12-23 10:00:00', ['spt_version_constraint' => '5.0.0', 'content_length' => 20 * $this->mb]);
    $addon = Addon::factory()->for($older)->create(['created_at' => '2026-12-20 11:00:00']);
    AddonVersion::factory()->for($addon)
        ->create(['mod_version_constraint' => '>=0.0.0', 'created_at' => '2026-12-20 11:00:00', 'content_length' => 50 * $this->mb]);

    $report = ($this->report)(kind: $kind, line: $line);

    expect(($this->tile)($report, 'authors')['total'])->toBe($authors)
        ->and(Arr::only(($this->values)($report['typical_size']['rows'], 'value'), ['2026-12-20', '2026-12-23']))->toBe(['2026-12-20' => $sizes[0], '2026-12-23' => $sizes[1]]);
})->with([
    'everything' => [null, null, 3, [30.0, 20.0]],
    'mods' => [StatsSubject::Mod, null, 2, [10.0, 20.0]],
    'addons' => [StatsSubject::Addon, null, 1, [50.0, null]],
    'SPT 4.1' => [null, 4001, 2, [30.0, null]],
    'SPT 5.0' => [null, 5000, 1, [null, 20.0]],
    'Legacy' => [null, 0, 0, [null, null]],
]);

it('makes the lines add up to the total for downloads, uploads, views and size', function (): void {
    foreach ([5000, 4001, 4000, 3011, 3010, 3009, 3008, 0] as $index => $line) {
        $count = $index + 1;
        ($this->day)($count <= 4 ? '2026-12-20' : '2026-12-24', [
            'new_items' => $count,
            'updates' => 2 * $count,
            'downloads' => 3 * $count,
            'views' => 5 * $count,
            'bytes' => $count * 256 * $this->mb,
        ], $line);
    }

    ($this->day)('2026-12-20', ['new_items' => 1, 'updates' => 1, 'downloads' => 1, 'views' => 1, 'bytes' => 256 * $this->mb], kind: StatsSubject::Addon);

    $report = ($this->report)();
    $totals = array_column($report['summary'], 'total', 'key');
    $sums = array_map(
        fn (array $series): int|float => array_sum(array_map(fn (string $field): int|float => array_sum(($this->values)($series['rows'], $field)), array_keys($series['labels']))),
        $report['by_line'],
    );

    expect($sums)->toBe(['downloads' => 109, 'uploads' => 110, 'views' => 181, 'size' => 9.25])
        ->and($totals)->toMatchArray(['new_mods' => 36, 'new_addons' => 1, 'updates' => 73, 'downloads' => 109, 'views' => 181])
        ->and(array_sum(($this->values)($report['total_size']['rows'], 'value')))->toBe(9.25);
});

it('gives the five newest lines a series and folds the rest and Legacy into Older', function (): void {
    foreach ([3009, 0, 5000, 3011, 4000, 3010, 4001] as $downloads => $line) {
        ($this->day)('2026-12-20', ['downloads' => $downloads + 1], $line);
    }

    $byLine = ($this->report)()['by_line'];

    expect($byLine['downloads']['labels'])->toBe([
        'line1' => 'SPT 5.0',
        'line2' => 'SPT 4.1',
        'line3' => 'SPT 4.0',
        'line4' => 'SPT 3.11',
        'line5' => 'SPT 3.10',
        'older' => 'Older',
    ])
        ->and(collect($byLine['downloads']['rows'])->firstWhere('date', '2026-12-20'))->toBe([
            'date' => '2026-12-20',
            'label' => 'Dec 20',
            'line1' => 3,
            'line2' => 7,
            'line3' => 5,
            'line4' => 4,
            'line5' => 6,
            'older' => 3,
        ])
        ->and($byLine['views']['labels'])->toBeEmpty();
});

it('keeps a line on the same field when the range changes', function (): void {
    ($this->day)('2026-12-20', ['downloads' => 1], 5001, StatsSubject::Addon);
    ($this->day)('2026-09-01', ['downloads' => 1], 5000);
    ($this->day)('2026-12-20', ['downloads' => 1], 4001);

    expect(($this->report)('7', StatsSubject::Mod)['by_line']['downloads']['labels'])->toBe(['line3' => 'SPT 4.1'])
        ->and(($this->report)('120', StatsSubject::Mod)['by_line']['downloads']['labels'])->toBe(['line2' => 'SPT 5.0', 'line3' => 'SPT 4.1'])
        ->and(($this->report)('7')['by_line']['downloads']['labels'])->toBe(['line1' => 'SPT 5.1', 'line3' => 'SPT 4.1']);
});

it('has no comparison for All, or when a figure started inside the previous period', function (): void {
    ($this->day)('2026-12-01', ['downloads' => 1]);
    ($this->day)('2026-12-13', ['views' => 50]);
    ($this->day)('2026-12-20', ['downloads' => 5, 'views' => 60]);

    $week = array_column(($this->report)()['summary'], 'change', 'key');
    $all = array_column(($this->report)('all')['summary'], 'change', 'key');

    expect($week['downloads'])->toBe(['value' => 5, 'absolute' => true])
        ->and($week['updates'])->toBe(['value' => 0, 'absolute' => true])
        ->and($week['views'])->toBeNull()
        ->and(array_filter($all))->toBeEmpty();
});

it('compares uploads of a line that has no older figures', function (): void {
    ($this->day)('2026-12-01', ['updates' => 1]);
    ($this->day)('2026-12-20', ['updates' => 3], 5000);

    expect(($this->tile)(($this->report)(line: 5000), 'updates'))->toMatchArray(['total' => 3, 'change' => ['value' => 3, 'absolute' => true]]);
});

it('compares uploads only when the table reaches back to the previous period', function (string $firstDay, array $compared): void {
    ($this->day)($firstDay, ['updates' => 20, 'bytes' => $this->gb]);
    ($this->day)('2026-12-20', ['updates' => 30, 'bytes' => $this->gb]);

    $changes = array_column(($this->report)()['summary'], 'change', 'key');

    expect(array_keys(array_filter($changes, is_array(...))))->toBe($compared);
})->with([
    'from its first day' => ['2026-12-12', ['new_mods', 'new_addons', 'updates', 'size', 'authors']],
    'from its second day' => ['2026-12-13', []],
]);

it('has no comparison while one of the kinds shown started inside the previous period', function (): void {
    ($this->day)('2026-12-01', ['views' => 50]);
    ($this->day)('2026-12-13', ['views' => 50], kind: StatsSubject::Addon);

    expect(($this->tile)(($this->report)(), 'views')['change'])->toBeNull()
        ->and(($this->tile)(($this->report)(kind: StatsSubject::Addon), 'views')['change'])->toBeNull()
        ->and(($this->tile)(($this->report)(kind: StatsSubject::Mod), 'views')['change'])->not->toBeNull();
});

it('has no size comparison when nothing was uploaded in the previous period', function (): void {
    ($this->day)('2026-12-01', ['updates' => 1]);
    ($this->day)('2026-12-20', ['updates' => 1, 'bytes' => $this->gb]);

    $changes = array_column(($this->report)()['summary'], 'change', 'key');

    expect($changes['size'])->toBeNull()
        ->and($changes['updates'])->toBe(['value' => 1, 'absolute' => true]);
});

it('leaves days before a figure was recorded as gaps', function (): void {
    ($this->day)('2026-12-20', ['downloads' => 4]);

    $report = ($this->report)();

    expect($report['since'])->toBe(['downloads' => '2026-12-20', 'views' => null])
        ->and($report['traffic'][1])->toBe([
            'date' => '2026-12-19',
            'label' => 'Dec 19',
            'downloads' => null,
            'views' => null,
            'partial' => false,
            'release' => null,
        ])
        ->and(array_values(($this->values)($report['traffic'], 'downloads')))->toBe([null, null, 4, 0, 0, 0, 0]);
});

it('sums days into months without the days before the range', function (): void {
    ($this->day)('2026-09-25', ['downloads' => 9, 'updates' => 9]);
    ($this->day)('2026-11-30', ['downloads' => 5, 'updates' => 1]);
    ($this->day)('2026-12-01', ['downloads' => 3, 'updates' => 1]);
    ($this->day)('2026-12-24', ['downloads' => 4, 'updates' => 1]);

    $report = ($this->report)('90', grain: 'monthly');

    expect(($this->values)($report['traffic'], 'downloads'))->toBe(['2026-09-01' => 0, '2026-10-01' => 0, '2026-11-01' => 5, '2026-12-01' => 7])
        ->and(($this->values)($report['uploads']['rows'], 'updates'))->toBe(['2026-09-01' => 0, '2026-10-01' => 0, '2026-11-01' => 1, '2026-12-01' => 2]);
});

it('has no size comparison when more than a tenth of the uploads have no known size', function (string $date, int $withoutSize, ?array $change): void {
    foreach (['2026-12-12' => 1, '2026-12-23' => 2, '2026-12-24' => 1] as $day => $gigabytes) {
        ($this->day)($day, [
            'new_items' => 5,
            'updates' => 15,
            'bytes' => $gigabytes * $this->gb,
            'files_without_size' => $day === $date ? $withoutSize : 0,
        ]);
    }

    expect(($this->tile)(($this->report)(), 'size')['change'])->toBe($change);
})->with([
    'a tenth in the current period' => ['2026-12-23', 2, ['value' => 100.0, 'absolute' => false]],
    'more in the current period' => ['2026-12-23', 3, null],
    'a tenth in the previous period' => ['2026-12-12', 2, ['value' => 100.0, 'absolute' => false]],
    'more in the previous period' => ['2026-12-12', 3, null],
    'more on today only' => ['2026-12-24', 3, ['value' => 100.0, 'absolute' => false]],
]);

it('uses the median for typical size and leaves out files without one', function (): void {
    $mod = ($this->mod)(User::factory()->create(), '2026-12-01 10:00:00');

    foreach ([1, 2, 900] as $size) {
        ($this->version)($mod, '2026-12-20 10:00:00', ['content_length' => $size * $this->mb]);
    }

    ($this->version)($mod, '2026-12-20 10:00:00', ['content_length' => null]);
    ($this->version)($mod, '2026-12-21 10:00:00', ['content_length' => $this->mb]);
    ($this->version)($mod, '2026-12-21 10:00:00', ['content_length' => 4 * $this->mb]);
    ($this->version)($mod, '2026-12-22 10:00:00', ['content_length' => null]);

    $typicalSize = ($this->report)()['typical_size'];

    expect(array_keys($typicalSize['labels']))->toBe(['value'])
        ->and(array_values(($this->values)($typicalSize['rows'], 'value')))->toBe([null, null, 2.0, 2.5, null, null, null]);
});

it('switches total size to MB when no bucket reaches 1 GB', function (): void {
    ($this->day)('2026-12-20', ['bytes' => 512 * $this->mb], 5000);
    ($this->day)('2026-12-20', ['bytes' => 256 * $this->mb], 4001);
    ($this->day)('2026-12-21', ['bytes' => 768 * $this->mb], 4001);

    $inMegabytes = ($this->report)();

    ($this->day)('2026-12-20', ['bytes' => 256 * $this->mb], 4000);
    (new StatsState)->bumpVersion();
    $inGigabytes = ($this->report)();

    expect($inMegabytes['size_unit'])->toBe('MB')
        ->and(($this->values)($inMegabytes['total_size']['rows'], 'value')['2026-12-20'])->toBe(768.0)
        ->and(($this->values)($inMegabytes['by_line']['size']['rows'], 'line1')['2026-12-20'])->toBe(512.0)
        ->and($inGigabytes['size_unit'])->toBe('GB')
        ->and(($this->values)($inGigabytes['total_size']['rows'], 'value')['2026-12-20'])->toBe(1.0)
        ->and(($this->values)($inGigabytes['by_line']['size']['rows'], 'line1')['2026-12-20'])->toBe(0.5);
});

it('counts an author once and ignores content without an owner', function (): void {
    ($this->day)('2026-12-01', ['updates' => 1]);
    [$busy, $updater, $today, $earlier] = User::factory()->count(4)->create();

    $mod = ($this->mod)($busy, '2026-12-19 10:00:00');
    ($this->version)($mod, '2026-12-19 10:00:00');
    ($this->version)($mod, '2026-12-20 10:00:00');
    Addon::factory()->for($mod)->create(['owner_id' => $busy->id, 'created_at' => '2026-12-21 10:00:00']);

    $updated = ($this->mod)($updater, '2026-11-01 10:00:00');
    ($this->version)($updated, '2026-11-01 10:00:00');
    ($this->version)($updated, '2026-12-22 10:00:00');

    ($this->mod)($today, '2026-12-24 10:00:00');
    ($this->mod)($earlier, '2026-12-14 10:00:00');
    ($this->version)(($this->mod)(null, '2026-12-20 10:00:00'), '2026-12-20 10:00:00');

    expect(($this->tile)(($this->report)(), 'authors'))->toBe([
        'key' => 'authors',
        'label' => 'Active authors',
        'total' => 3,
        'change' => ['value' => 1, 'absolute' => true],
    ]);
});

it('says when addon views started only when both kinds are shown', function (): void {
    ($this->day)('2026-12-01', ['views' => 1]);
    ($this->day)('2026-12-20', ['views' => 1], kind: StatsSubject::Addon);

    $both = ($this->report)();

    expect($both['addon_views_since'])->toBe('2026-12-20')
        ->and($both['since']['views'])->toBe('2026-12-01')
        ->and(($this->report)(kind: StatsSubject::Mod)['addon_views_since'])->toBeNull();

    $addons = ($this->report)(kind: StatsSubject::Addon);

    expect($addons['addon_views_since'])->toBeNull()
        ->and($addons['since']['views'])->toBe('2026-12-20');

    $this->travelTo(CarbonImmutable::parse('2026-12-26 12:00:00', 'UTC'));

    expect(($this->report)()['addon_views_since'])->toBeNull();
});

it('reports zeros for every range when the table is empty', function (string $range): void {
    $report = ($this->report)($range);

    expect($this->service->lines())->toBeEmpty()
        ->and($this->service->firstDay()->toDateTimeString())->toBe('2026-12-24 00:00:00')
        ->and(array_column($report['summary'], 'total', 'key'))->toBe(['new_mods' => 0, 'new_addons' => 0, 'updates' => 0, 'downloads' => 0, 'views' => 0, 'size' => 0, 'authors' => 0])
        ->and(array_filter(array_column($report['summary'], 'change')))->toBeEmpty()
        ->and(Arr::except(array_last($report['uploads']['rows']), ['date', 'label']))->toBe(['updates' => 0, 'new_mods' => 0, 'new_addons' => 0])
        ->and(Arr::only(array_last($report['traffic']), ['downloads', 'views']))->toBe(['downloads' => null, 'views' => null])
        ->and(array_column($report['by_line'], 'labels'))->toBe([[], [], [], []])
        ->and(array_last($report['total_size']['rows'])['value'])->toBe(0)
        ->and(array_last($report['typical_size']['rows'])['value'])->toBeNull()
        ->and(Arr::only($report, ['size_unit', 'files_without_size', 'since', 'addon_views_since']))->toBe([
            'size_unit' => 'MB',
            'files_without_size' => 0,
            'since' => ['downloads' => null, 'views' => null],
            'addon_views_since' => null,
        ]);
})->with(StatsRange::SITE_RANGES);

it('reports every range while the table holds only yesterday and today', function (string $range): void {
    ($this->day)('2026-12-23', ['new_items' => 1, 'updates' => 2, 'downloads' => 30, 'views' => 40, 'bytes' => $this->gb]);
    ($this->day)('2026-12-23', ['downloads' => 3, 'views' => 4], kind: StatsSubject::Addon);
    ($this->day)('2026-12-24', ['updates' => 1, 'downloads' => 5, 'views' => 6, 'bytes' => $this->gb]);

    $report = ($this->report)($range);

    expect(array_column($report['summary'], 'total', 'key'))->toBe(['new_mods' => 1, 'new_addons' => 0, 'updates' => 3, 'downloads' => 38, 'views' => 50, 'size' => 2 * $this->gb, 'authors' => 0])
        ->and(array_filter(array_column($report['summary'], 'change')))->toBeEmpty()
        ->and(array_sum(($this->values)($report['uploads']['rows'], 'updates')))->toBe(3)
        ->and(array_sum(($this->values)($report['traffic'], 'downloads')))->toBe(38)
        ->and(array_sum(($this->values)($report['by_line']['downloads']['rows'], 'line1')))->toBe(38)
        ->and(array_sum(($this->values)($report['total_size']['rows'], 'value')))->toBe(2.0)
        ->and($report['since'])->toBe(['downloads' => '2026-12-23', 'views' => '2026-12-23']);
})->with(StatsRange::SITE_RANGES);

it('serves a fresh report once the stats version changes', function (): void {
    ($this->day)('2026-12-20', ['downloads' => 4]);
    $downloads = fn (): int => ($this->tile)(($this->report)(), 'downloads')['total'];

    expect($downloads())->toBe(4);

    ($this->day)('2026-12-21', ['downloads' => 3]);
    expect($downloads())->toBe(4);

    (new StatsState)->bumpVersion();
    expect($downloads())->toBe(7);
});
