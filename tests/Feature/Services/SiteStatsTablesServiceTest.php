<?php

declare(strict_types=1);

use App\Enums\StatsSubject;
use App\Models\Addon;
use App\Models\AddonCountryDailyDownload;
use App\Models\AddonDailyStat;
use App\Models\AddonVersion;
use App\Models\AddonVersionDailyDownload;
use App\Models\Mod;
use App\Models\ModCategory;
use App\Models\ModCountryDailyDownload;
use App\Models\ModDailyStat;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\ModVersionDailyDownload;
use App\Models\SptVersion;
use App\Services\SiteStatsTablesService;
use App\Support\DataTransferObjects\SiteStatsFilters;
use App\Support\DataTransferObjects\StatsRange;
use App\Support\Stats\StatsState;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;

// With this date, 7 days start on December 18. Rising compares December 18 to 23 with December 12 to 17.
beforeEach(function (): void {
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-24 12:00:00', 'UTC'));

    foreach (['4.1.0' => '2026-07-31 22:00:00', '5.0.0' => '2026-12-22 13:00:00'] as $version => $publishDate) {
        SptVersion::factory()->create(['version' => $version, 'publish_date' => $publishDate]);
    }

    // The factories pick random dates and parents, so uploads need both set.
    $this->mod = fn (string $name, array $attributes = []): Mod => Mod::factory()
        ->create(['name' => $name, 'created_at' => '2024-01-01 10:00:00', ...$attributes]);
    $this->addon = fn (string $name, Mod $mod, array $attributes = []): Addon => Addon::factory()->for($mod)
        ->create(['name' => $name, 'created_at' => '2024-01-01 10:00:00', ...$attributes]);
    $this->version = fn (Mod $mod, string $constraint, string $createdAt = '2026-12-01 10:00:00', array $attributes = []): ModVersion => ModVersion::factory()->for($mod)
        ->create(['spt_version_constraint' => $constraint, 'created_at' => $createdAt, ...$attributes]);
    $this->addonVersion = fn (Addon $addon, string $createdAt = '2026-12-01 10:00:00', array $attributes = []): AddonVersion => AddonVersion::factory()->for($addon)
        ->create(['mod_version_constraint' => '>=0.0.0', 'created_at' => $createdAt, ...$attributes]);

    $this->daily = fn (Mod|Addon $item, string $date, int $downloads = 0, int $views = 0): ModDailyStat|AddonDailyStat => $item instanceof Mod
        ? ModDailyStat::factory()->create(['mod_id' => $item->id, 'date' => $date, 'downloads' => $downloads, 'views' => $views])
        : AddonDailyStat::factory()->create(['addon_id' => $item->id, 'date' => $date, 'downloads' => $downloads, 'views' => $views]);
    $this->versionDaily = fn (ModVersion|AddonVersion $version, string $date, int $downloads): ModVersionDailyDownload|AddonVersionDailyDownload => $version instanceof ModVersion
        ? ModVersionDailyDownload::factory()->create(['mod_version_id' => $version->id, 'mod_id' => $version->mod_id, 'date' => $date, 'downloads' => $downloads])
        : AddonVersionDailyDownload::factory()->create(['addon_version_id' => $version->id, 'addon_id' => $version->addon_id, 'date' => $date, 'downloads' => $downloads]);

    $this->tables = fn (string $range = '7', ?StatsSubject $kind = null, ?int $line = null): array => resolve(SiteStatsTablesService::class)
        ->tables(new SiteStatsFilters($kind, $line, StatsRange::forSite($range, null, CarbonImmutable::parse('2020-11-28', 'UTC'))));
    $this->values = fn (?array $rows): array => array_column($rows ?? [], 'value', 'name');
});

it('ranks downloads and views across mods and addons, ten at most', function (): void {
    foreach (range(1, 10) as $number) {
        $mod = ($this->mod)('Mod '.$number);
        ($this->daily)($mod, '2026-12-18', downloads: 9 * $number, views: 100 - $number);
        ($this->daily)($mod, '2026-12-24', downloads: $number);
        ($this->daily)($mod, '2026-12-17', downloads: 1000, views: 1000);
    }

    $addon = ($this->addon)('Addon', $mod);
    ($this->daily)($addon, '2026-12-20', downloads: 55, views: 200);

    $tables = ($this->tables)();

    expect(($this->values)($tables['most_downloaded']))->toBe([
        'Mod 10' => 100,
        'Mod 9' => 90,
        'Mod 8' => 80,
        'Mod 7' => 70,
        'Mod 6' => 60,
        'Addon' => 55,
        'Mod 5' => 50,
        'Mod 4' => 40,
        'Mod 3' => 30,
        'Mod 2' => 20,
    ])
        ->and(($this->values)($tables['most_viewed']))->toBe([
            'Addon' => 200,
            'Mod 1' => 99,
            'Mod 2' => 98,
            'Mod 3' => 97,
            'Mod 4' => 96,
            'Mod 5' => 95,
            'Mod 6' => 94,
            'Mod 7' => 93,
            'Mod 8' => 92,
            'Mod 9' => 91,
        ])
        ->and($tables['most_downloaded'][0])->toBe([
            'kind' => 'mod',
            'name' => 'Mod 10',
            'url' => route('mod.stats', ['modId' => $mod->id, 'slug' => $mod->slug]),
            'badges' => [],
            'value' => 100,
            'detail' => null,
        ])
        ->and($tables['most_downloaded'][5])->toBe([
            'kind' => 'addon',
            'name' => 'Addon',
            'url' => route('addon.stats', ['addonId' => $addon->id, 'slug' => $addon->slug]),
            'badges' => [],
            'value' => 55,
            'detail' => null,
        ]);
});

it('puts the newest first when counts are equal', function (): void {
    foreach (['First', 'Second', 'Third'] as $name) {
        ($this->daily)(($this->mod)($name), '2026-12-20', downloads: 5, views: 5);
    }

    $tables = ($this->tables)();

    expect(array_column($tables['most_downloaded'], 'name'))->toBe(['Third', 'Second', 'First'])
        ->and(array_column($tables['most_viewed'], 'name'))->toBe(['Third', 'Second', 'First']);
});

it('keeps mods and addons apart when they share an ID', function (): void {
    $mod = ($this->mod)('Mod');
    $modVersion = ($this->version)($mod, '4.1.0');
    $parent = ($this->mod)('Parent');
    ($this->version)($parent, '5.0.0');
    $addon = ($this->addon)('Addon', $parent, ['id' => $mod->id]);
    $addonVersion = ($this->addonVersion)($addon, attributes: ['id' => $modVersion->id]);
    ($this->daily)($mod, '2026-12-23', downloads: 3, views: 10);
    ($this->daily)($addon, '2026-12-23', downloads: 5, views: 4);
    ($this->versionDaily)($modVersion, '2026-12-23', 3);
    ($this->versionDaily)($addonVersion, '2026-12-23', 5);

    $lists = fn (?StatsSubject $kind = null, ?int $line = null): array => array_map(
        $this->values,
        array_intersect_key(($this->tables)(kind: $kind, line: $line), ['most_downloaded' => true, 'most_viewed' => true]),
    );

    expect($lists())->toBe(['most_downloaded' => ['Addon' => 5, 'Mod' => 3], 'most_viewed' => ['Mod' => 10, 'Addon' => 4]])
        ->and($lists(StatsSubject::Mod))->toBe(['most_downloaded' => ['Mod' => 3], 'most_viewed' => ['Mod' => 10]])
        ->and($lists(StatsSubject::Addon))->toBe(['most_downloaded' => ['Addon' => 5], 'most_viewed' => ['Addon' => 4]])
        ->and($lists(line: 4001))->toBe(['most_downloaded' => ['Mod' => 3], 'most_viewed' => ['Mod' => 10]])
        ->and($lists(line: 5000))->toBe(['most_downloaded' => ['Addon' => 5], 'most_viewed' => ['Addon' => 4]]);
});

it('counts a version under its newest line when a line is picked', function (?int $line, array $downloads): void {
    $mod = ($this->mod)('Mod');
    $addon = ($this->addon)('Addon', $mod);
    ($this->versionDaily)(($this->version)($mod, '4.1.0 || 5.0.0'), '2026-12-20', 30);
    ($this->versionDaily)(($this->version)($mod, '5.0.0', '2026-12-22 14:00:00'), '2026-12-23', 20);
    ($this->versionDaily)(($this->version)($mod, '4.1.0'), '2026-12-20', 7);
    ($this->versionDaily)(($this->version)($mod, ''), '2026-12-20', 4);
    ($this->versionDaily)(($this->addonVersion)($addon), '2026-12-20', 3);
    ($this->daily)($mod, '2026-12-20', downloads: 41);
    ($this->daily)($mod, '2026-12-23', downloads: 20);
    ($this->daily)($addon, '2026-12-20', downloads: 3);

    expect(($this->values)(($this->tables)(line: $line)['most_downloaded']))->toBe($downloads);
})->with([
    'all lines' => [null, ['Mod' => 61, 'Addon' => 3]],
    'SPT 5.0' => [5000, ['Mod' => 50, 'Addon' => 3]],
    'SPT 4.1' => [4001, ['Mod' => 7]],
    'Legacy' => [0, ['Mod' => 4]],
    'a line without content' => [3011, []],
]);

it('counts views under the line the mod had that day', function (): void {
    $mod = ($this->mod)('Mod');
    ($this->version)($mod, '4.1.0');
    ($this->version)($mod, '5.0.0', '2026-12-22 14:00:00');
    ($this->daily)($mod, '2026-12-21', views: 40);
    ($this->daily)($mod, '2026-12-22', views: 70);
    ($this->daily)($mod, '2026-12-23', views: 100);
    ($this->daily)(($this->mod)('Without versions'), '2026-12-23', views: 5);

    $views = fn (?int $line): array => ($this->values)(($this->tables)(line: $line)['most_viewed']);

    expect($views(null))->toBe(['Mod' => 210, 'Without versions' => 5])
        ->and($views(4001))->toBe(['Mod' => 40])
        ->and($views(5000))->toBe(['Mod' => 170])
        ->and($views(0))->toBe(['Without versions' => 5]);
});

it('counts every day of a long range once when a line is picked', function (): void {
    $mod = ($this->mod)('Mod');
    ($this->version)($mod, '4.1.0', '2026-08-01 10:00:00');

    foreach (['2026-08-26' => 1000, '2026-08-27' => 1, '2026-09-26' => 2, '2026-09-27' => 4, '2026-12-24' => 8] as $date => $views) {
        ($this->daily)($mod, $date, views: $views);
    }

    expect(($this->values)(($this->tables)('120', line: 4001)['most_viewed']))->toBe(['Mod' => 15]);
});

it('caps downloads and views at 240 days but not uploads', function (string $range, ?int $line): void {
    $mod = ($this->mod)('Mod', ['created_at' => '2026-02-01 10:00:00', 'category_id' => ModCategory::factory()->create(['title' => 'Weapons'])->id]);
    $version = ($this->version)($mod, '4.1.0', '2026-02-01 10:00:00', ['version' => '1.2.3', 'content_length' => 500]);

    foreach (['2026-04-28' => 1000, '2026-04-29' => 10, '2026-12-20' => 20] as $date => $count) {
        ($this->daily)($mod, $date, downloads: $count, views: 2 * $count);
        ($this->versionDaily)($version, $date, $count);
        ModCountryDailyDownload::factory()->create(['mod_id' => $mod->id, 'date' => $date, 'country_code' => 'US', 'downloads' => $count]);
    }

    $tables = ($this->tables)($range, line: $line);

    expect($tables['window_days'])->toBe(240)
        ->and($tables['views_window_days'])->toBe(240)
        ->and(($this->values)($tables['most_downloaded']))->toBe(['Mod' => 30])
        ->and(($this->values)($tables['most_viewed']))->toBe(['Mod' => 60])
        ->and(array_column($tables['countries'], 'downloads', 'code'))->toBe(['US' => 30])
        ->and($tables['categories'])->toBe([['title' => 'Weapons', 'uploads' => 1, 'downloads' => 30, 'views' => 60]])
        ->and(array_column($tables['largest_files'], 'value', 'detail'))->toBe(['1.2.3' => 500]);
})->with(['365', 'all'])->with(['all lines' => null, 'SPT 4.1' => 4001]);

it('ranks rising items by downloads gained, not by percentage', function (): void {
    $counts = [
        'Small' => ['2026-12-11' => 400, '2026-12-17' => 1, '2026-12-18' => 20],
        'Big' => ['2026-12-12' => 500, '2026-12-23' => 600],
        'New' => ['2026-12-20' => 3],
        'Falling' => ['2026-12-13' => 50, '2026-12-20' => 40],
        'Only today' => ['2026-12-14' => 5, '2026-12-19' => 5, '2026-12-24' => 1000],
    ];

    foreach ($counts as $name => $days) {
        $mod = ($this->mod)($name);

        foreach ($days as $date => $downloads) {
            ($this->daily)($mod, $date, downloads: $downloads);
        }
    }

    $tables = ($this->tables)();

    expect(($this->values)($tables['fastest_rising']))->toBe(['Big' => 100, 'Small' => 19, 'New' => 3])
        ->and($tables['rising_days'])->toBe(7);
});

it('narrows the rising list to the picked line', function (): void {
    $mod = ($this->mod)('Mod');
    $older = ($this->version)($mod, '4.1.0');
    $newer = ($this->version)($mod, '5.0.0', '2026-12-22 14:00:00');
    ($this->versionDaily)($older, '2026-12-12', 10);
    ($this->versionDaily)($older, '2026-12-23', 30);
    ($this->versionDaily)($newer, '2026-12-23', 5);
    ($this->daily)($mod, '2026-12-12', downloads: 10);
    ($this->daily)($mod, '2026-12-23', downloads: 35);

    $rising = fn (?int $line): array => ($this->values)(($this->tables)(line: $line)['fastest_rising']);

    expect($rising(null))->toBe(['Mod' => 25])
        ->and($rising(4001))->toBe(['Mod' => 20])
        ->and($rising(5000))->toBe(['Mod' => 5]);
});

it('shortens the rising window to the history there is', function (): void {
    $mod = ($this->mod)('Mod');

    foreach (['2026-11-14' => 10, '2026-12-03' => 5, '2026-12-04' => 40, '2026-12-23' => 2] as $date => $downloads) {
        ($this->daily)($mod, $date, downloads: $downloads);
    }

    $tables = ($this->tables)('90');

    expect($tables['rising_days'])->toBe(21)
        ->and(($this->values)($tables['fastest_rising']))->toBe(['Mod' => 27]);
});

it('fits the windows to the range and to when downloads and views were first counted', function (string $range, int $downloadsStart, int $viewsStart, array $days): void {
    $mod = ($this->mod)('Mod');
    $today = CarbonImmutable::now('UTC');
    ($this->daily)($mod, $today->subDays($downloadsStart)->toDateString(), downloads: 1);
    ($this->daily)($mod, $today->subDays($viewsStart)->toDateString(), views: 1);

    $tables = ($this->tables)($range);

    expect([$tables['window_days'], $tables['views_window_days'], $tables['rising_days']])->toBe($days)
        ->and($tables['fastest_rising'])->toBeArray();
})->with([
    'the shortest history that can be compared' => ['7', 12, 3, [7, 4, 7]],
    'a range the history covers once' => ['30', 40, 31, [30, 30, 21]],
    'a range the history covers twice' => ['30', 240, 231, [30, 30, 30]],
    'a range longer than the history' => ['90', 40, 31, [41, 32, 21]],
    'a year with a few months of history' => ['365', 135, 126, [136, 127, 68]],
    'a year with the full history' => ['365', 240, 239, [240, 240, 120]],
    'everything with the full history' => ['all', 240, 238, [240, 239, 120]],
]);

it('covers from when the first kind was counted, but compares only from the last', function (?StatsSubject $kind, array $days): void {
    $mod = ($this->mod)('Mod');
    $addon = ($this->addon)('Addon', $mod);
    ($this->daily)($mod, '2026-11-14', downloads: 1);
    ($this->daily)($mod, '2026-11-24', views: 1);
    ($this->daily)($addon, '2026-12-04', downloads: 1);
    ($this->daily)($addon, '2026-12-14', views: 1);

    $tables = ($this->tables)('90', $kind);

    expect([$tables['window_days'], $tables['views_window_days'], $tables['rising_days']])->toBe($days);
})->with([
    'both' => [null, [41, 31, 11]],
    'mods' => [StatsSubject::Mod, [41, 31, 21]],
    'addons' => [StatsSubject::Addon, [21, 11, 11]],
]);

it('has no rising list with less than a week to compare', function (): void {
    $mod = ($this->mod)('Mod');
    ($this->daily)($mod, '2026-12-13', downloads: 1);
    ($this->daily)($mod, '2026-12-23', downloads: 50);

    $tables = ($this->tables)('30');

    expect($tables['fastest_rising'])->toBeNull()
        ->and(($this->values)($tables['most_downloaded']))->toBe(['Mod' => 51]);
});

it('lists each mod once in the largest files', function (): void {
    $mod = ($this->mod)('Mod');
    $version = ($this->version)($mod, '4.1.0', '2026-12-19 10:00:00', ['version' => '1.0.0', 'content_length' => 100]);
    ($this->version)($mod, '4.1.0', '2026-12-20 10:00:00', ['version' => '1.1.0', 'content_length' => 900]);
    ($this->version)($mod, '4.1.0', '2026-12-17 10:00:00', ['version' => '0.9.0', 'content_length' => 5000]);
    ModVersionBuild::factory()->for($version, 'modVersion')->create([
        'spt_version_constraint' => '5.0.0',
        'content_length' => 1200,
        'created_at' => '2026-12-22 14:00:00',
    ]);
    ($this->version)(($this->mod)('Other mod'), '4.1.0', '2026-12-20 10:00:00', ['version' => '2.0.0', 'content_length' => 500]);
    ($this->version)(($this->mod)('Unknown size'), '4.1.0', '2026-12-20 10:00:00', ['content_length' => null]);
    ($this->addonVersion)(($this->addon)('Addon', $mod), '2026-12-20 10:00:00', ['version' => '3.0.0', 'content_length' => 700]);

    $files = fn (?int $line = null): array => array_map(
        fn (array $row): array => [$row['name'], $row['value'], $row['detail']],
        ($this->tables)(line: $line)['largest_files'],
    );

    expect($files())->toBe([['Mod', 1200, '1.0.0'], ['Addon', 700, '3.0.0'], ['Other mod', 500, '2.0.0']])
        ->and($files(4001))->toBe([['Mod', 900, '1.1.0'], ['Addon', 700, '3.0.0'], ['Other mod', 500, '2.0.0']])
        ->and($files(5000))->toBe([['Mod', 1200, '1.0.0']]);
});

it('groups mods without a category under Uncategorized, and has no categories for addons', function (): void {
    [$weapons, $traders] = ModCategory::factory()->count(2)->sequence(['title' => 'Weapons'], ['title' => 'Traders'])->create();
    $uncategorized = ($this->mod)('Uncategorized mod', ['category_id' => null]);
    ($this->daily)($uncategorized, '2026-12-20', downloads: 100);
    ($this->daily)(($this->mod)('Rifle', ['category_id' => $weapons->id]), '2026-12-20', downloads: 10, views: 5);
    ($this->daily)(($this->mod)('Pistol', ['category_id' => $weapons->id]), '2026-12-20', downloads: 20, views: 1);
    ($this->mod)('New trader', ['category_id' => $traders->id, 'created_at' => '2026-12-20 10:00:00']);
    ($this->daily)(($this->addon)('Addon', $uncategorized, ['created_at' => '2026-12-20 10:00:00']), '2026-12-20', downloads: 500, views: 500);

    $categories = [
        ['title' => 'Uncategorized', 'uploads' => 0, 'downloads' => 100, 'views' => 0],
        ['title' => 'Weapons', 'uploads' => 0, 'downloads' => 30, 'views' => 6],
        ['title' => 'Traders', 'uploads' => 1, 'downloads' => 0, 'views' => 0],
    ];

    expect(($this->tables)()['categories'])->toBe($categories)
        ->and(($this->tables)(kind: StatsSubject::Mod)['categories'])->toBe($categories)
        ->and(($this->tables)(kind: StatsSubject::Addon)['categories'])->toBeNull();
});

it('counts uploads per category under the line of the upload', function (?int $line, int $uploads): void {
    $mod = ($this->mod)('Mod', ['created_at' => '2026-12-20 10:00:00']);
    ($this->version)($mod, '4.1.0', '2026-12-20 10:00:00');
    ($this->version)($mod, '4.1.0', '2026-12-21 10:00:00');
    ($this->version)($mod, '5.0.0', '2026-12-23 10:00:00');

    expect(array_column(($this->tables)(line: $line)['categories'], 'uploads'))->toBe([$uploads]);
})->with([
    'all lines' => [null, 3],
    'SPT 4.1' => [4001, 2],
    'SPT 5.0' => [5000, 1],
]);

it('shows badges for unpublished and disabled items', function (): void {
    $attributes = ['created_at' => '2024-01-01 10:00:00'];
    $live = ($this->mod)('Live without owner', ['owner_id' => null]);
    $items = [
        [$live, 50],
        [Mod::factory()->unpublished()->create(['name' => 'Draft', ...$attributes]), 40],
        [Mod::factory()->disabled()->create(['name' => 'Disabled mod', ...$attributes]), 30],
        [Addon::factory()->for($live)->unpublished()->create(['name' => 'Draft addon', ...$attributes]), 20],
        [Addon::factory()->for($live)->detached()->create(['name' => 'Detached addon', ...$attributes]), 10],
    ];

    foreach ($items as [$item, $downloads]) {
        ($this->daily)($item, '2026-12-20', downloads: $downloads);
    }

    expect(array_column(($this->tables)()['most_downloaded'], 'badges', 'name'))->toBe([
        'Live without owner' => [],
        'Draft' => ['Unpublished'],
        'Disabled mod' => ['Disabled'],
        'Draft addon' => ['Unpublished'],
        'Detached addon' => ['Detached'],
    ]);
});

it('ignores the SPT line for countries', function (?int $line): void {
    $mod = ($this->mod)('Mod');
    $addon = ($this->addon)('Addon', $mod);
    ($this->version)($mod, '4.1.0');

    foreach (['US' => 20, 'DE' => 10] as $country => $downloads) {
        ModCountryDailyDownload::factory()->create(['mod_id' => $mod->id, 'date' => '2026-12-20', 'country_code' => $country, 'downloads' => $downloads]);
    }

    ModCountryDailyDownload::factory()->create(['mod_id' => $mod->id, 'date' => '2026-12-21', 'country_code' => 'US', 'downloads' => 10]);
    ModCountryDailyDownload::factory()->create(['mod_id' => $mod->id, 'date' => '2026-12-17', 'country_code' => 'FR', 'downloads' => 99]);
    AddonCountryDailyDownload::factory()->create(['addon_id' => $addon->id, 'date' => '2026-12-20', 'country_code' => 'US', 'downloads' => 20]);

    expect(($this->tables)(line: $line)['countries'])->toBe([
        ['code' => 'US', 'label' => 'United States', 'downloads' => 50, 'share' => 83.3],
        ['code' => 'DE', 'label' => 'Germany', 'downloads' => 10, 'share' => 16.7],
    ])
        ->and(array_column(($this->tables)(kind: StatsSubject::Mod, line: $line)['countries'], 'downloads', 'code'))->toBe(['US' => 30, 'DE' => 10]);
})->with(['all lines' => null, 'SPT 4.1' => 4001, 'SPT 5.0' => 5000, 'Legacy' => 0]);

it('is empty for every range when there is nothing', function (string $range, int $windowDays, ?int $line): void {
    expect(($this->tables)($range, line: $line))->toBe([
        'categories' => [],
        'countries' => [],
        'most_downloaded' => [],
        'most_viewed' => [],
        'fastest_rising' => null,
        'largest_files' => [],
        'window_days' => $windowDays,
        'views_window_days' => $windowDays,
        'rising_days' => 1,
    ]);
})->with([['7', 7], ['30', 30], ['90', 90], ['120', 120], ['365', 240], ['all', 240]])->with(['all lines' => null, 'SPT 4.1' => 4001]);

it('serves fresh tables once the stats version changes', function (): void {
    $mod = ($this->mod)('Mod');
    ($this->daily)($mod, '2026-12-20', downloads: 4);
    $downloads = fn (): array => ($this->values)(($this->tables)()['most_downloaded']);

    expect($downloads())->toBe(['Mod' => 4]);

    ($this->daily)($mod, '2026-12-21', downloads: 3);
    expect($downloads())->toBe(['Mod' => 4]);

    (new StatsState)->bumpVersion();
    expect($downloads())->toBe(['Mod' => 7]);
});
