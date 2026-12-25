<?php

declare(strict_types=1);

use App\Enums\StatsSubject;
use App\Models\Addon;
use App\Models\AddonDailyStat;
use App\Models\AddonVersion;
use App\Models\AddonVersionDailyDownload;
use App\Models\Mod;
use App\Models\ModDailyStat;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\ModVersionDailyDownload;
use App\Models\SptVersion;
use App\Support\Stats\SiteStatsCollector;
use App\Support\Stats\SptLineMap;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Tests\Support\StatsFixtures;

beforeEach(function (): void {
    Queue::fake();

    foreach (['4.1.0' => '2026-07-31 22:00:00', '5.0.0' => '2026-12-22 13:00:00'] as $version => $publishDate) {
        SptVersion::factory()->create(['version' => $version, 'publish_date' => $publishDate]);
    }

    $this->mod = Mod::factory()->create(['created_at' => '2026-12-01 10:00:00']);

    // The build's SPT versions are resolved from the constraint when the version is saved.
    $this->version = fn (string $constraint, string $createdAt = '2026-12-01 10:00:00', array $attributes = []): ModVersion => ModVersion::factory()
        ->create(['mod_id' => $this->mod->id, 'spt_version_constraint' => $constraint, 'created_at' => $createdAt, ...$attributes]);
    $this->storeDownloads = fn (ModVersion $version, int $downloads): ModVersionDailyDownload => ModVersionDailyDownload::factory()
        ->create(['mod_version_id' => $version->id, 'mod_id' => $version->mod_id, 'date' => '2026-12-23', 'downloads' => $downloads]);
    $this->collect = fn (string $date = '2026-12-23', StatsSubject $kind = StatsSubject::Mod): array => resolve(SiteStatsCollector::class)
        ->forDay($kind, CarbonImmutable::parse($date, 'UTC'), SptLineMap::load());
});

it('has every figure, empty when there is nothing', function (): void {
    $empty = ['new_items' => [], 'updates' => [], 'downloads' => [], 'views' => [], 'bytes' => [], 'files_without_size' => []];

    expect(($this->collect)())->toBe($empty)
        ->and(($this->collect)(kind: StatsSubject::Addon))->toBe($empty);
});

it('counts a first version with its mod and later versions as updates', function (): void {
    $mod = Mod::factory()->create(['created_at' => '2026-12-23 09:00:00']);

    foreach (['4.1.0', '4.1.0', '5.0.0'] as $constraint) {
        ($this->version)($constraint, '2026-12-23 09:00:00', ['mod_id' => $mod->id]);
    }

    $figures = ($this->collect)();

    expect($figures['new_items'])->toBe([4001 => 1])
        ->and($figures['updates'])->toEqual([4001 => 1, 5000 => 1]);
});

it('counts a new mod under the line of its first version, or Legacy without one', function (): void {
    $mod = Mod::factory()->create(['created_at' => '2026-12-21 09:00:00']);

    expect(($this->collect)('2026-12-21')['new_items'])->toBe([0 => 1]);

    ($this->version)('4.1.0 || 5.0.0', '2026-12-23 09:00:00', ['mod_id' => $mod->id]);

    expect(($this->collect)('2026-12-21')['new_items'])->toBe([5000 => 1])
        ->and(($this->collect)('2026-12-23')['updates'])->toBeEmpty();
});

it('takes the oldest version as the first one, whatever its ID', function (): void {
    $mod = Mod::factory()->create(['created_at' => '2026-12-21 09:00:00']);
    ($this->version)('5.0.0', '2026-12-23 09:00:00', ['mod_id' => $mod->id]);
    ($this->version)('4.1.0', '2026-12-21 09:00:00', ['mod_id' => $mod->id]);

    $oldest = ($this->collect)('2026-12-21');
    $newest = ($this->collect)('2026-12-23');

    expect($oldest['new_items'])->toBe([4001 => 1])
        ->and($oldest['updates'])->toBeEmpty()
        ->and($newest['updates'])->toBe([5000 => 1]);
});

it('counts unpublished, disabled and held uploads', function (): void {
    $createdAt = '2026-12-23 09:00:00';
    $unpublished = Mod::factory()->unpublished()->create(['created_at' => $createdAt]);
    $disabled = Mod::factory()->disabled()->create(['created_at' => $createdAt]);
    ($this->version)('4.1.0', $createdAt, ['mod_id' => $unpublished->id, 'published_at' => null, 'content_length' => 100]);
    ($this->version)('4.1.0', $createdAt, ['mod_id' => $disabled->id, 'disabled' => true, 'content_length' => 100]);
    ($this->version)('4.1.0');
    $held = ($this->version)('4.1.0', $createdAt, ['content_length' => 100]);
    $held->builds()->sole()->update(['held_at' => $createdAt]);
    $addon = Addon::factory()->unpublished()->disabled()->for($this->mod)->create(['created_at' => $createdAt]);
    AddonVersion::factory()->for($addon)->disabled()->held()->create([
        'mod_version_constraint' => '>=0.0.0',
        'published_at' => null,
        'created_at' => $createdAt,
        'content_length' => 70,
    ]);

    $mods = ($this->collect)();
    $addons = ($this->collect)(kind: StatsSubject::Addon);

    expect($mods['new_items'])->toBe([4001 => 2])
        ->and($mods['updates'])->toBe([4001 => 1])
        ->and($mods['bytes'])->toBe([4001 => 300])
        ->and($addons['new_items'])->toBe([4001 => 1])
        ->and($addons['bytes'])->toBe([4001 => 70]);
});

it('puts uploads on their UTC day', function (): void {
    foreach (['2026-12-22 23:59:59' => 100, '2026-12-23 00:00:00' => 200] as $createdAt => $size) {
        $mod = Mod::factory()->create(['created_at' => $createdAt]);
        ($this->version)('4.1.0', $createdAt, ['mod_id' => $mod->id, 'content_length' => $size]);
        ($this->version)('4.1.0', $createdAt, ['mod_id' => $mod->id, 'content_length' => $size]);
    }

    $before = ($this->collect)('2026-12-22');
    $after = ($this->collect)('2026-12-23');

    expect($before['new_items'])->toBe([4001 => 1])
        ->and($before['updates'])->toBe([4001 => 1])
        ->and($before['bytes'])->toBe([4001 => 200])
        ->and($after['new_items'])->toBe([4001 => 1])
        ->and($after['updates'])->toBe([4001 => 1])
        ->and($after['bytes'])->toBe([4001 => 400]);
});

it('adds a late build to bytes but not to updates', function (): void {
    $version = ($this->version)('4.1.0', attributes: ['content_length' => 100]);
    ModVersionBuild::factory()->for($version, 'modVersion')->create([
        'spt_version_constraint' => '5.0.0',
        'content_length' => 500,
        'created_at' => '2026-12-23 09:00:00',
    ]);

    $figures = ($this->collect)();

    expect($figures['bytes'])->toBe([5000 => 500])
        ->and($figures['updates'])->toBeEmpty()
        ->and($figures['new_items'])->toBeEmpty();
});

it('counts files without a known size separately', function (): void {
    ($this->version)('4.1.0', '2026-12-23 09:00:00', ['content_length' => null]);
    ($this->version)('4.1.0', '2026-12-23 09:00:00', ['content_length' => 0]);

    $figures = ($this->collect)();

    expect($figures['files_without_size'])->toBe([4001 => 2])
        ->and($figures['bytes'])->toBeEmpty();
});

it('splits downloads by the recorded line', function (): void {
    $version = ($this->version)('4.1.0 || 5.0.0');
    ($this->storeDownloads)($version, 5);
    StatsFixtures::download($version, '2026-12-23 00:00:00', times: 3, minorLine: 4001);
    StatsFixtures::download($version, '2026-12-23 23:59:59', times: 2, minorLine: 5000);
    StatsFixtures::download($version, '2026-12-24 00:00:00', times: 4, minorLine: 5000);

    expect(($this->collect)()['downloads'])->toEqual([4001 => 3, 5000 => 2]);
});

it('uses the build for events from before lines were recorded', function (): void {
    $version = ($this->version)('4.1.0');
    $olderBuild = $version->builds()->sole();
    $newerBuild = ModVersionBuild::factory()->for($version, 'modVersion')->create([
        'spt_version_constraint' => '5.0.0',
        'created_at' => '2026-12-22 14:00:00',
    ]);
    ($this->storeDownloads)($version, 5);
    StatsFixtures::download($version, '2026-12-23 10:00:00', times: 3, sptLine: 4, buildId: $olderBuild->id);
    StatsFixtures::download($version, '2026-12-23 10:00:00', times: 2, sptLine: 5, buildId: $newerBuild->id);

    expect(($this->collect)()['downloads'])->toEqual([4001 => 3, 5000 => 2]);
});

it('puts downloads without a matching event under the version line', function (): void {
    $version = ($this->version)('4.1.0');
    ($this->storeDownloads)($version, 5);
    StatsFixtures::download($version, '2026-12-23 10:00:00', times: 2, minorLine: 5000);

    expect(($this->collect)()['downloads'])->toEqual([5000 => 2, 4001 => 3]);
});

it('puts downloads of a deleted build, or without event data, under the version line', function (): void {
    $version = ($this->version)('4.1.0');
    ($this->storeDownloads)($version, 5);
    StatsFixtures::download($version, '2026-12-23 10:00:00', times: 3, sptLine: 5, buildId: 999_999);
    StatsFixtures::download($version, '2026-12-23 10:00:00', times: 2);

    expect(($this->collect)()['downloads'])->toBe([4001 => 5]);
});

it('never hands out more downloads than are stored', function (): void {
    $version = ($this->version)('4.1.0');
    ($this->storeDownloads)($version, 2);
    StatsFixtures::download($version, '2026-12-23 10:00:00', times: 4, minorLine: 4001);
    StatsFixtures::download($version, '2026-12-23 10:00:00', minorLine: 5000);

    expect(($this->collect)()['downloads'])->toEqual([5000 => 1, 4001 => 1]);
});

it('makes the lines add up to the stored downloads of all versions', function (): void {
    $tooFewEvents = ($this->version)('4.1.0');
    $tooManyEvents = ($this->version)('5.0.0');
    $noEvents = ($this->version)('');
    $notStored = ($this->version)('4.1.0');
    ($this->storeDownloads)($tooFewEvents, 7);
    ($this->storeDownloads)($tooManyEvents, 3);
    ($this->storeDownloads)($noEvents, 4);
    StatsFixtures::download($tooFewEvents, '2026-12-23 10:00:00', times: 2, minorLine: 5000);
    StatsFixtures::download($tooManyEvents, '2026-12-23 10:00:00', times: 9, minorLine: 5000);
    StatsFixtures::download($notStored, '2026-12-23 10:00:00', times: 6, minorLine: 4001);

    expect(($this->collect)()['downloads'])->toEqual([5000 => 5, 4001 => 5, 0 => 4]);
});

it('counts views under the newest line of the mod that day', function (): void {
    ($this->version)('4.1.0');
    ($this->version)('5.0.0', '2026-12-23 10:00:00');
    ModDailyStat::factory()->create(['mod_id' => $this->mod->id, 'date' => '2026-12-22', 'views' => 40]);
    ModDailyStat::factory()->create(['mod_id' => $this->mod->id, 'date' => '2026-12-23', 'views' => 70]);

    expect(($this->collect)('2026-12-22')['views'])->toBe([4001 => 40])
        ->and(($this->collect)('2026-12-23')['views'])->toBe([5000 => 70]);
});

it('keeps mods and addons apart when they share an ID', function (): void {
    $modVersion = ($this->version)('4.1.0');
    $parent = Mod::factory()->create(['created_at' => '2026-12-01 10:00:00']);
    ($this->version)('5.0.0', attributes: ['mod_id' => $parent->id]);
    $addon = Addon::factory()->for($parent)->create(['id' => $this->mod->id, 'created_at' => '2026-12-02 10:00:00']);
    $addonVersion = AddonVersion::factory()->for($addon)->create([
        'id' => $modVersion->id,
        'mod_version_constraint' => '>=0.0.0',
        'created_at' => '2026-12-02 10:00:00',
    ]);
    ($this->storeDownloads)($modVersion, 3);
    AddonVersionDailyDownload::factory()->create(['addon_version_id' => $addonVersion->id, 'addon_id' => $addon->id, 'date' => '2026-12-23', 'downloads' => 2]);
    ModDailyStat::factory()->create(['mod_id' => $this->mod->id, 'date' => '2026-12-23', 'views' => 10]);
    AddonDailyStat::factory()->create(['addon_id' => $addon->id, 'date' => '2026-12-23', 'views' => 4]);
    StatsFixtures::download($modVersion, '2026-12-23 10:00:00', times: 3, minorLine: 4001);
    StatsFixtures::download($addonVersion, '2026-12-23 10:00:00', times: 2, minorLine: 5000);

    $mods = ($this->collect)();
    $addons = ($this->collect)(kind: StatsSubject::Addon);

    expect($mods['downloads'])->toBe([4001 => 3])
        ->and($mods['views'])->toBe([4001 => 10])
        ->and($addons['downloads'])->toBe([5000 => 2])
        ->and($addons['views'])->toBe([5000 => 4]);
});
