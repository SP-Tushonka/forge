<?php

declare(strict_types=1);

use App\Enums\StatsSubject;
use App\Jobs\SyncModStatsForDayJob;
use App\Models\Addon;
use App\Models\AddonCountryDailyDownload;
use App\Models\AddonDailyStat;
use App\Models\AddonVersion;
use App\Models\AddonVersionDailyDownload;
use App\Models\Mod;
use App\Models\ModCountryDailyDownload;
use App\Models\ModDailyStat;
use App\Models\ModSptLineDailyDownload;
use App\Models\ModVersion;
use App\Models\ModVersionDailyDownload;
use App\Models\SiteDailyStat;
use App\Models\SptVersion;
use App\Support\Stats\StatsState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();
    $this->travelTo('2026-12-20 12:00:00');
    SptVersion::factory()->create(['version' => '4.1.0', 'publish_date' => '2026-07-31 22:00:00']);

    $mod = Mod::factory()->create(['created_at' => '2026-12-18 10:00:00']);
    $modVersion = ModVersion::factory()->create([
        'mod_id' => $mod->id,
        'spt_version_constraint' => '4.1.0',
        'content_length' => 100,
        'created_at' => '2026-12-18 10:00:00',
    ]);
    $addon = Addon::factory()->for($mod)->create(['created_at' => '2026-12-19 10:00:00']);
    $addonVersion = AddonVersion::factory()->for($addon)->create([
        'mod_version_constraint' => '>=0.0.0',
        'content_length' => 70,
        'created_at' => '2026-12-19 10:00:00',
    ]);

    ModVersionDailyDownload::factory()->create(['mod_version_id' => $modVersion->id, 'mod_id' => $mod->id, 'date' => '2026-12-19', 'downloads' => 3]);
    ModDailyStat::factory()->create(['mod_id' => $mod->id, 'date' => '2026-12-19', 'views' => 40]);
    ModCountryDailyDownload::factory()->create(['mod_id' => $mod->id, 'date' => '2026-12-19']);
    AddonVersionDailyDownload::factory()->create(['addon_version_id' => $addonVersion->id, 'addon_id' => $addon->id, 'date' => '2026-12-19', 'downloads' => 2]);
    AddonDailyStat::factory()->create(['addon_id' => $addon->id, 'date' => '2026-12-19', 'views' => 4]);
    AddonCountryDailyDownload::factory()->create(['addon_id' => $addon->id, 'date' => '2026-12-19']);

    // date, kind, line, new_items, updates, downloads, views, bytes, files_without_size
    $this->totals = fn (): array => DB::table('site_daily_stats')
        ->orderBy('kind')
        ->orderBy('date')
        ->get(['date', 'kind', 'spt_line', 'new_items', 'updates', 'downloads', 'views', 'bytes', 'files_without_size'])
        ->map(fn (stdClass $row): array => array_values((array) $row))
        ->all();
});

it('fills uploads, sizes, downloads and views from the stored rows', function (): void {
    $version = resolve(StatsState::class)->version();

    $this->artisan('app:backfill-site-stats')
        ->expectsOutputToContain('Filled 3 days, skipped 0 that already had totals.')
        ->assertSuccessful();

    expect(($this->totals)())->toEqual([
        ['2026-12-19', 'addon', 4001, 1, 0, 2, 4, 70, 0],
        ['2026-12-18', 'mod', 4001, 1, 0, 0, 0, 100, 0],
        ['2026-12-19', 'mod', 4001, 0, 0, 3, 40, 0, 0],
    ])->and(resolve(StatsState::class)->version())->toBe($version + 1);
});

it('skips days that already have totals for that kind', function (): void {
    SiteDailyStat::factory()->create(['date' => '2026-12-19', 'kind' => StatsSubject::Mod, 'new_items' => 9]);

    $this->artisan('app:backfill-site-stats')
        ->expectsOutputToContain('Filled 2 days, skipped 1 that already had totals.')
        ->assertSuccessful();

    expect(($this->totals)())->toEqual([
        ['2026-12-19', 'addon', 4001, 1, 0, 2, 4, 70, 0],
        ['2026-12-18', 'mod', 4001, 1, 0, 0, 0, 100, 0],
        ['2026-12-19', 'mod', 4001, 9, 0, 0, 0, 0, 0],
    ]);
});

it('changes nothing on a second run', function (): void {
    $this->artisan('app:backfill-site-stats')->assertSuccessful();
    $first = ($this->totals)();

    $this->travel(1)->hours();
    $this->artisan('app:backfill-site-stats')
        ->expectsOutputToContain('Filled 0 days, skipped 3 that already had totals.')
        ->assertSuccessful();

    expect(($this->totals)())->toBe($first);
});

it('fills today as well', function (): void {
    ModDailyStat::factory()->create(['mod_id' => DB::table('mods')->value('id'), 'date' => '2026-12-20', 'views' => 6]);

    $this->artisan('app:backfill-site-stats')
        ->expectsOutputToContain('Filled 4 days, skipped 0 that already had totals.')
        ->assertSuccessful();

    expect(($this->totals)())->toContainEqual(['2026-12-20', 'mod', 4001, 0, 0, 0, 6, 0, 0]);
});

it('counts a new mod under the line of its unpublished first version', function (): void {
    SptVersion::factory()->create(['version' => '4.0.0', 'publish_date' => '2025-10-11 19:30:00']);
    $mod = Mod::factory()->create(['created_at' => '2026-12-17 10:00:00']);
    ModVersion::factory()->for($mod)
        ->create(['version' => '1.0.0', 'spt_version_constraint' => '4.0.0', 'content_length' => 10, 'published_at' => null, 'created_at' => '2026-12-17 10:00:00']);
    ModVersion::factory()->for($mod)
        ->create(['version' => '1.1.0', 'spt_version_constraint' => '4.1.0', 'content_length' => 20, 'created_at' => '2026-12-17 12:00:00']);

    $this->artisan('app:backfill-site-stats')->assertSuccessful();

    expect(($this->totals)())->toContainEqual(['2026-12-17', 'mod', 4000, 1, 0, 0, 0, 10, 0])
        ->toContainEqual(['2026-12-17', 'mod', 4001, 0, 1, 0, 0, 20, 0]);
});

it('finishes on an empty database', function (): void {
    DB::table('addons')->delete();
    DB::table('mods')->delete();

    $this->artisan('app:backfill-site-stats')
        ->expectsOutputToContain('Filled 0 days, skipped 0 that already had totals.')
        ->assertSuccessful();

    expect(($this->totals)())->toBeEmpty();
});

it('never touches the per-mod tables or calls Cloudflare', function (): void {
    Http::preventStrayRequests();
    Http::fake();
    $perMod = fn (): array => array_map(
        fn (string $model): array => $model::query()->orderBy('id')->get()->toArray(),
        [ModDailyStat::class, ModVersionDailyDownload::class, ModCountryDailyDownload::class, AddonDailyStat::class, AddonVersionDailyDownload::class, AddonCountryDailyDownload::class, ModSptLineDailyDownload::class],
    );
    $before = $perMod();

    $this->artisan('app:backfill-site-stats')->assertSuccessful();

    expect($perMod())->toBe($before);
    Http::assertNothingSent();
    Queue::assertNotPushed(SyncModStatsForDayJob::class);
});
