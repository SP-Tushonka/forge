<?php

declare(strict_types=1);

use App\Enums\StatsSubject;
use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\SptVersion;
use App\Support\Stats\SptLine;
use App\Support\Stats\SptLineMap;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();

    foreach (['3.11.0' => '2025-10-04 02:24:00', '4.0.0' => '2025-10-11 19:30:00', '4.1.0' => '2026-07-31 22:00:00', '4.1.6' => '1986-04-25 23:23:00', '5.0.0' => '2026-12-22 13:00:00', '5.1.0' => null] as $version => $publishDate) {
        SptVersion::factory()->create(['version' => $version, 'publish_date' => $publishDate]);
    }

    $this->mod = Mod::factory()->create();

    // The build's SPT versions are resolved from the constraint when the version is saved.
    $this->version = fn (string $constraint, string $createdAt = '2026-12-01 10:00:00', string $version = '1.0.0'): ModVersion => ModVersion::factory()
        ->for($this->mod)
        ->create(['version' => $version, 'spt_version_constraint' => $constraint, 'created_at' => $createdAt]);
    $this->day = fn (string $date): CarbonImmutable => CarbonImmutable::parse($date, 'UTC');
});

it('uses the newest line released on the day', function (): void {
    $version = ($this->version)('4.1.0 || 5.0.0');
    $build = $version->builds()->sole();

    $map = SptLineMap::load();

    expect($map->build($build->id, ($this->day)('2026-12-21')))->toBe(4001)
        ->and($map->build($build->id, ($this->day)('2026-12-22')))->toBe(5000)
        ->and($map->version(StatsSubject::Mod, $version->id, ($this->day)('2026-12-21 23:59:59')))->toBe(4001)
        ->and($map->version(StatsSubject::Mod, $version->id, ($this->day)('2026-12-22 00:00:00')))->toBe(5000)
        ->and($map->version(StatsSubject::Mod, $version->id, CarbonImmutable::parse('2026-12-22 08:00:00', 'Asia/Tokyo')))->toBe(4001);
});

it('falls back to the newest covered line when none is released', function (): void {
    $version = ($this->version)('5.1.0');

    expect(SptLineMap::load()->version(StatsSubject::Mod, $version->id, ($this->day)('2026-12-23')))->toBe(5001);
});

it('ignores the import dates of 3.x lines', function (): void {
    $version = ($this->version)('3.11.0 || 4.0.0', '2024-07-01 10:00:00');

    expect(SptLineMap::load()->version(StatsSubject::Mod, $version->id, ($this->day)('2024-08-01')))->toBe(3011);
});

it('dates a line by its lowest patch', function (): void {
    $version = ($this->version)('4.0.0 || 4.1.6', '2026-07-01 10:00:00');

    $map = SptLineMap::load();

    expect($map->version(StatsSubject::Mod, $version->id, ($this->day)('2026-07-30')))->toBe(4000)
        ->and($map->version(StatsSubject::Mod, $version->id, ($this->day)('2026-07-31')))->toBe(4001);
});

it('ignores builds added after the day', function (): void {
    $version = ($this->version)('4.1.0');
    $late = ModVersionBuild::factory()->for($version, 'modVersion')->create([
        'spt_version_constraint' => '5.0.0',
        'created_at' => '2026-12-23 23:59:59',
    ]);

    $map = SptLineMap::load();

    expect($map->version(StatsSubject::Mod, $version->id, ($this->day)('2026-12-22')))->toBe(4001)
        ->and($map->version(StatsSubject::Mod, $version->id, ($this->day)('2026-12-23')))->toBe(5000)
        ->and($map->build($late->id, ($this->day)('2026-12-23')))->toBe(5000);
});

it('ignores parent mod versions added after the day', function (): void {
    ($this->version)('4.1.0');
    ($this->version)('5.0.0', '2026-12-23 10:00:00');
    $addonVersion = AddonVersion::factory()
        ->for(Addon::factory()->for($this->mod))
        ->create(['mod_version_constraint' => '>=0.0.0', 'created_at' => '2026-12-02 10:00:00']);

    $map = SptLineMap::load();

    expect($map->version(StatsSubject::Addon, $addonVersion->id, ($this->day)('2026-12-22')))->toBe(4001)
        ->and($map->version(StatsSubject::Addon, $addonVersion->id, ($this->day)('2026-12-23')))->toBe(5000);
});

it('gives a mod its newest line on that day', function (): void {
    ($this->version)('5.0.0', '2026-12-23 10:00:00');
    ($this->version)('4.1.0');

    $map = SptLineMap::load();

    expect($map->item(StatsSubject::Mod, $this->mod->id, ($this->day)('2026-12-22')))->toBe(4001)
        ->and($map->item(StatsSubject::Mod, $this->mod->id, ($this->day)('2026-12-23')))->toBe(5000);
});

it('gives an addon the newest line of the versions it had on that day', function (): void {
    ($this->version)('4.1.0');
    ($this->version)('5.0.0', version: '2.0.0');
    $addon = Addon::factory()->for($this->mod)->create();
    AddonVersion::factory()->for($addon)->create(['mod_version_constraint' => '1.0.0', 'created_at' => '2026-12-02 10:00:00']);
    AddonVersion::factory()->for($addon)->create(['mod_version_constraint' => '2.0.0', 'created_at' => '2026-12-23 10:00:00']);

    $map = SptLineMap::load();

    expect($map->item(StatsSubject::Addon, $addon->id, ($this->day)('2026-12-22')))->toBe(4001)
        ->and($map->item(StatsSubject::Addon, $addon->id, ($this->day)('2026-12-23')))->toBe(5000);
});

it('returns Legacy without SPT versions, and null for a deleted build', function (): void {
    $legacy = ($this->version)('');
    $legacyBuild = $legacy->builds()->sole();
    $buildless = ($this->version)('4.1.0');
    $deletedBuild = $buildless->builds()->sole();
    DB::table('mod_version_builds')->where('id', $deletedBuild->id)->delete();
    $addonVersion = AddonVersion::factory()->create(['mod_version_constraint' => '>=0.0.0']);

    $map = SptLineMap::load();
    $day = ($this->day)('2026-12-23');

    expect($map->build($legacyBuild->id, $day))->toBe(SptLine::LEGACY)
        ->and($map->version(StatsSubject::Mod, $legacy->id, $day))->toBe(SptLine::LEGACY)
        ->and($map->build($deletedBuild->id, $day))->toBeNull()
        ->and($map->version(StatsSubject::Mod, $buildless->id, $day))->toBe(SptLine::LEGACY)
        ->and($map->item(StatsSubject::Mod, $this->mod->id, $day))->toBe(SptLine::LEGACY)
        ->and($map->version(StatsSubject::Addon, $addonVersion->id, $day))->toBe(SptLine::LEGACY);
});
