<?php

declare(strict_types=1);

use App\Enums\StatsSource;
use App\Enums\StatsSubject;
use App\Jobs\SyncModStatsForDayJob;
use App\Models\AddonDailyStat;
use App\Models\AddonVersion;
use App\Models\Mod;
use App\Models\ModDailyStat;
use App\Models\ModVersion;
use App\Models\ModVersionDailyDownload;
use App\Models\SiteDailyStat;
use App\Support\Stats\SiteStatsSync;
use App\Support\Stats\StatsState;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\StatsFixtures;

beforeEach(function (): void {
    Queue::fake();
    config([
        'services.cloudflare.analytics_token' => 'test-token',
        'services.cloudflare.zone_id' => 'zone-123',
        'app.url' => 'https://forge.example.test',
    ]);
    $this->travelTo(CarbonImmutable::parse('2026-09-18 12:00:00', 'UTC'));
    $this->version = ModVersion::factory()->create();
    $this->modId = $this->version->mod_id;
    $this->state = resolve(StatsState::class);
    $this->runJob = fn (string $date) => app()->call([new SyncModStatsForDayJob($date), 'handle']);
});

it('syncs downloads and views for a recent day', function (): void {
    StatsFixtures::download($this->version, '2026-09-17 09:00:00', 'DE', 3);
    Http::fake(['api.cloudflare.com/*' => Http::response(StatsFixtures::cloudflareGroups([
        StatsFixtures::pageViews(sprintf('/mod/%d/slug', $this->modId), 20),
    ]))]);

    ($this->runJob)('2026-09-17');

    expect(ModDailyStat::query()->sole()->only(['mod_id', 'downloads', 'views']))
        ->toBe(['mod_id' => $this->modId, 'downloads' => 3, 'views' => 20])
        ->and($this->state->lastSynced(StatsSource::Downloads))->not->toBeNull()
        ->and($this->state->lastSynced(StatsSource::Views))->not->toBeNull()
        ->and($this->state->version())->toBe(3);
});

it('refreshes the site totals after the per-mod numbers', function (): void {
    StatsFixtures::download($this->version, '2026-09-17 09:00:00', 'DE', 3);
    Http::fake(['api.cloudflare.com/*' => Http::response(StatsFixtures::cloudflareGroups([
        StatsFixtures::pageViews(sprintf('/mod/%d/slug', $this->modId), 20),
    ]))]);

    ($this->runJob)('2026-09-17');

    expect(SiteDailyStat::query()->sole()->only(['date', 'kind', 'downloads', 'views']))
        ->toBe(['date' => '2026-09-17', 'kind' => StatsSubject::Mod, 'downloads' => 3, 'views' => 20]);
});

it('keeps past site totals when a mod is deleted', function (): void {
    $mod = Mod::factory()->create(['created_at' => '2026-09-17 08:00:00']);
    $version = ModVersion::factory()->for($mod)->create(['created_at' => '2026-09-17 08:00:00', 'content_length' => 500]);
    StatsFixtures::download($version, '2026-09-17 09:00:00', 'DE', 3);
    Http::fake(['api.cloudflare.com/*' => Http::response(StatsFixtures::cloudflareGroups([
        StatsFixtures::pageViews(sprintf('/mod/%d/slug', $mod->id), 20),
    ]))]);
    ($this->runJob)('2026-09-17');
    $before = SiteDailyStat::all()->toArray();

    $mod->delete();
    ($this->runJob)('2026-09-17');

    expect(ModDailyStat::query()->count())->toBe(0)
        ->and($before)->toHaveCount(1)
        ->and(SiteDailyStat::all()->toArray())->toBe($before)
        ->and(SiteDailyStat::query()->sole()->only(['downloads', 'views', 'bytes']))->toBe(['downloads' => 3, 'views' => 20, 'bytes' => 500]);
});

it('logs a failing site total without failing the job', function (): void {
    StatsFixtures::download($this->version, '2026-09-17 09:00:00', 'DE', 3);
    Http::fake(['api.cloudflare.com/*' => Http::response(StatsFixtures::cloudflareGroups([
        StatsFixtures::pageViews(sprintf('/mod/%d/slug', $this->modId), 20),
    ]))]);
    app()->bind(SiteStatsSync::class, fn (): never => throw new RuntimeException('site totals broke'));
    Log::spy();

    ($this->runJob)('2026-09-17');

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Site stats failed for a day'
            && $context === ['date' => '2026-09-17', 'error' => 'site totals broke'])
        ->once();
    expect(ModDailyStat::query()->sole()->only(['downloads', 'views']))->toBe(['downloads' => 3, 'views' => 20])
        ->and($this->state->version())->toBe(2);
});

it('keeps stored views when Cloudflare fails and still syncs downloads', function (): void {
    ModDailyStat::factory()->create(['mod_id' => $this->modId, 'date' => '2026-09-17', 'downloads' => 0, 'views' => 50]);
    StatsFixtures::download($this->version, '2026-09-17 09:00:00', 'DE', 3);
    Http::fake(['api.cloudflare.com/*' => Http::response([], 500)]);

    ($this->runJob)('2026-09-17');

    expect(ModDailyStat::query()->sole()->only(['downloads', 'views']))->toBe(['downloads' => 3, 'views' => 50])
        ->and($this->state->lastSynced(StatsSource::Views))->toBeNull()
        ->and($this->state->lastSynced(StatsSource::Downloads))->not->toBeNull();
});

it('does not ask Cloudflare about days older than its retention', function (): void {
    Http::fake();

    ($this->runJob)('2026-08-18');

    Http::assertNothingSent();
});

it('leaves the stats version alone when nothing changed', function (): void {
    StatsFixtures::download($this->version, '2026-09-17 09:00:00', 'DE', 3);
    Http::fake(['api.cloudflare.com/*' => Http::response(StatsFixtures::cloudflareGroups([
        StatsFixtures::pageViews(sprintf('/mod/%d/slug', $this->modId), 20),
    ]))]);

    ($this->runJob)('2026-09-17');
    $version = $this->state->version();
    ($this->runJob)('2026-09-17');

    expect($this->state->version())->toBe($version);
});

it('warns when a settled day drifts from the stored total', function (): void {
    ModDailyStat::factory()->create(['mod_id' => $this->modId, 'date' => '2026-09-10', 'downloads' => 0, 'views' => 100]);
    Http::fake(['api.cloudflare.com/*' => Http::response(StatsFixtures::cloudflareGroups([
        StatsFixtures::pageViews(sprintf('/mod/%d/slug', $this->modId), 110),
    ]))]);
    Log::spy();

    ($this->runJob)('2026-09-10');

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Stats drifted on a settled day'
            && $context === ['subject' => 'mod', 'date' => '2026-09-10', 'source' => 'views', 'stored' => 100, 'fresh' => 110])
        ->once();
    expect(ModDailyStat::query()->sole()->views)->toBe(110);
});

it('keeps full view counts when Cloudflare only has a sample', function (string $date): void {
    $rarelyViewed = Mod::factory()->create();
    ModDailyStat::factory()->create(['mod_id' => $this->modId, 'date' => $date, 'downloads' => 0, 'views' => 97]);
    ModDailyStat::factory()->create(['mod_id' => $rarelyViewed->id, 'date' => $date, 'downloads' => 0, 'views' => 3]);
    Http::fake(['api.cloudflare.com/*' => Http::response(StatsFixtures::cloudflareGroups([
        StatsFixtures::pageViews(sprintf('/mod/%d/slug', $this->modId), 120, interval: 10),
    ]))]);
    Log::spy();

    ($this->runJob)($date);

    Log::shouldNotHaveReceived('warning');
    expect(ModDailyStat::query()->orderBy('mod_id')->pluck('views', 'mod_id')->all())->toBe([$this->modId => 97, $rarelyViewed->id => 3])
        ->and($this->state->lastSynced(StatsSource::Views))->not->toBeNull();
})->with([
    'today' => '2026-09-18',
    'yesterday' => '2026-09-17',
    'a settled day' => '2026-08-28',
]);

it('keeps full addon view counts when Cloudflare only has a sample', function (): void {
    $stat = AddonDailyStat::factory()->create(['date' => '2026-09-10', 'downloads' => 0, 'views' => 43]);
    Http::fake(['api.cloudflare.com/*' => Http::response(StatsFixtures::cloudflareGroups([
        StatsFixtures::pageViews(sprintf('/addon/%d/slug', $stat->addon_id), 50, interval: 10),
    ]))]);

    ($this->runJob)('2026-09-10');

    expect(AddonDailyStat::query()->sole()->views)->toBe(43);
});

it('keeps stored views when Cloudflare returns an empty answer', function (): void {
    ModDailyStat::factory()->create(['mod_id' => $this->modId, 'date' => '2026-09-10', 'downloads' => 0, 'views' => 97]);
    Http::fake(['api.cloudflare.com/*' => Http::response(StatsFixtures::cloudflareGroups([]))]);

    ($this->runJob)('2026-09-10');

    expect(ModDailyStat::query()->sole()->views)->toBe(97);
});

it('takes sampled views for a day that is missing or far too low', function (int $stored): void {
    ModDailyStat::factory()->create(['mod_id' => $this->modId, 'date' => '2026-08-28', 'downloads' => 0, 'views' => $stored]);
    Http::fake(['api.cloudflare.com/*' => Http::response(StatsFixtures::cloudflareGroups([
        StatsFixtures::pageViews(sprintf('/mod/%d/slug', $this->modId), 130, interval: 10),
    ]))]);

    ($this->runJob)('2026-08-28');

    expect(ModDailyStat::query()->sole()->views)->toBe(130);
})->with([
    'missing' => 0,
    'far too low' => 100,
]);

it('replaces sampled views with full counts, even lower ones', function (): void {
    ModDailyStat::factory()->create(['mod_id' => $this->modId, 'date' => '2026-09-10', 'downloads' => 0, 'views' => 100]);
    Http::fake(['api.cloudflare.com/*' => Http::response(StatsFixtures::cloudflareGroups([
        StatsFixtures::pageViews(sprintf('/mod/%d/slug', $this->modId), 93),
    ]))]);

    ($this->runJob)('2026-09-10');

    expect(ModDailyStat::query()->sole()->views)->toBe(93);
});

it('does not warn about drift on days that may still change', function (): void {
    ModDailyStat::factory()->create(['mod_id' => $this->modId, 'date' => '2026-09-17', 'downloads' => 0, 'views' => 100]);
    Http::fake(['api.cloudflare.com/*' => Http::response(StatsFixtures::cloudflareGroups([
        StatsFixtures::pageViews(sprintf('/mod/%d/slug', $this->modId), 110),
    ]))]);
    Log::spy();

    ($this->runJob)('2026-09-17');

    Log::shouldNotHaveReceived('warning');
});

it('ignores views for mods that no longer exist', function (): void {
    Http::fake(['api.cloudflare.com/*' => Http::response(StatsFixtures::cloudflareGroups([
        StatsFixtures::pageViews(sprintf('/mod/%d/slug', $this->modId), 3),
        StatsFixtures::pageViews('/mod/999999/gone', 5),
    ]))]);

    ($this->runJob)('2026-09-17');

    expect(ModDailyStat::query()->pluck('views', 'mod_id')->all())->toBe([$this->modId => 3]);
});

it('is unique per day', function (): void {
    expect(new SyncModStatsForDayJob('2026-09-17')->uniqueId())->toBe('2026-09-17');
});

describe('addons', function (): void {
    beforeEach(function (): void {
        $this->addonVersion = AddonVersion::factory()->create();
        StatsFixtures::download($this->version, '2026-09-17 09:00:00', 'DE', 3);
        StatsFixtures::download($this->addonVersion, '2026-09-17 09:00:00', 'DE', 2);
        Http::fake(['api.cloudflare.com/*' => Http::response(StatsFixtures::cloudflareGroups([
            StatsFixtures::pageViews(sprintf('/mod/%d/slug', $this->modId), 20),
            StatsFixtures::pageViews(sprintf('/addon/%d/slug', $this->addonVersion->addon_id), 7),
        ]))]);
    });

    it('syncs mods and addons in the same run', function (): void {
        ($this->runJob)('2026-09-17');

        expect(ModDailyStat::query()->sole()->only(['downloads', 'views']))->toBe(['downloads' => 3, 'views' => 20])
            ->and(AddonDailyStat::query()->sole()->only(['addon_id', 'downloads', 'views']))
            ->toBe(['addon_id' => $this->addonVersion->addon_id, 'downloads' => 2, 'views' => 7]);
    });

    it('syncs only addons when asked, leaving mod rows and the last-synced marks alone', function (): void {
        app()->call([SyncModStatsForDayJob::forAddons('2026-09-17'), 'handle']);

        expect(AddonDailyStat::query()->sole()->downloads)->toBe(2)
            ->and(ModDailyStat::query()->count())->toBe(0)
            ->and($this->state->lastSynced(StatsSource::Downloads))->toBeNull()
            ->and($this->state->lastSynced(StatsSource::Views))->toBeNull();
    });

    it('leaves mod site totals alone on an addons-only run', function (): void {
        ModVersionDailyDownload::factory()->create(['mod_version_id' => $this->version->id, 'mod_id' => $this->modId, 'date' => '2026-09-17', 'downloads' => 50]);
        SiteDailyStat::factory()->create(['date' => '2026-09-17', 'kind' => StatsSubject::Mod, 'spt_line' => 0, 'downloads' => 40]);

        app()->call([SyncModStatsForDayJob::forAddons('2026-09-17'), 'handle']);

        expect(SiteDailyStat::query()->where('kind', StatsSubject::Mod)->sole()->downloads)->toBe(40)
            ->and(SiteDailyStat::query()->where('kind', StatsSubject::Addon)->sole()->only(['downloads', 'views']))
            ->toBe(['downloads' => 2, 'views' => 7]);
    });

    it('keeps mod numbers when the addon sync fails', function (): void {
        AddonDailyStat::query()->getConnection()->beforeExecuting(function (string $query): void {
            throw_if(str_contains($query, 'insert into') && str_contains($query, 'addon_'), RuntimeException::class, 'addon write failed');
        });

        expect(fn () => ($this->runJob)('2026-09-17'))->toThrow(RuntimeException::class, 'addon write failed')
            ->and(ModDailyStat::query()->sole()->only(['downloads', 'views']))->toBe(['downloads' => 3, 'views' => 20]);
    });
});

it('skips views only for the subject whose Cloudflare query fails', function (string $failing, int $modViews, int $addonViews): void {
    $addonVersion = AddonVersion::factory()->create();
    StatsFixtures::download($this->version, '2026-09-17 09:00:00', 'DE', 3);
    StatsFixtures::download($addonVersion, '2026-09-17 09:00:00', 'DE', 2);
    $groups = StatsFixtures::cloudflareGroups([
        StatsFixtures::pageViews(sprintf('/mod/%d/slug', $this->modId), 20),
        StatsFixtures::pageViews(sprintf('/addon/%d/slug', $addonVersion->addon_id), 7),
    ]);
    Http::fake(fn (Request $request) => (str_contains($request->body(), 'addon') ? 'addon' : 'mod') === $failing
        ? Http::response([], 500)
        : Http::response($groups));

    ($this->runJob)('2026-09-17');

    expect(ModDailyStat::query()->sole()->only(['downloads', 'views']))->toBe(['downloads' => 3, 'views' => $modViews])
        ->and(AddonDailyStat::query()->sole()->only(['downloads', 'views']))->toBe(['downloads' => 2, 'views' => $addonViews]);
})->with([
    'mods fail' => ['mod', 0, 7],
    'addons fail' => ['addon', 20, 0],
]);

it('keeps a separate unique ID for an addons-only run', function (): void {
    expect(SyncModStatsForDayJob::forAddons('2026-09-17')->uniqueId())->toBe('addons:2026-09-17');
});

it('runs a job queued before addon stats existed as a full sync', function (): void {
    $class = SyncModStatsForDayJob::class;
    $job = unserialize(sprintf('O:%d:"%s":1:{s:4:"date";s:10:"2026-09-17";}', mb_strlen($class), $class));

    expect($job->addonsOnly)->toBeFalse()
        ->and($job->uniqueId())->toBe('2026-09-17');
});
