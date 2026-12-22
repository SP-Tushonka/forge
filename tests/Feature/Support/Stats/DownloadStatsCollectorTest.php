<?php

declare(strict_types=1);

use App\Enums\StatsSubject;
use App\Enums\TrackingEventType;
use App\Models\AddonVersion;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\SptVersion;
use App\Support\Stats\DownloadStatsCollector;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\StatsFixtures;

beforeEach(function (): void {
    Queue::fake();
    $this->version = ModVersion::factory()->create();
    $this->collector = new DownloadStatsCollector;
    $this->day = CarbonImmutable::parse('2026-09-17', 'UTC');
});

it('counts one UTC day of downloads per version and country', function (): void {
    StatsFixtures::download($this->version, '2026-09-17 00:00:00', 'DE', 2);
    StatsFixtures::download($this->version, '2026-09-17 23:59:59', 'US');
    StatsFixtures::download($this->version, '2026-09-16 23:59:59', 'US');
    StatsFixtures::download($this->version, '2026-09-18 00:00:00', 'US');

    $rows = collect($this->collector->forDay(StatsSubject::Mod, $this->day))->sortBy('country_code')->values()->all();

    expect($rows)->toBe([
        ['version_id' => $this->version->id, 'subject_id' => $this->version->mod_id, 'country_code' => 'DE', 'spt_line' => 0, 'downloads' => 2],
        ['version_id' => $this->version->id, 'subject_id' => $this->version->mod_id, 'country_code' => 'US', 'spt_line' => 0, 'downloads' => 1],
    ]);
});

it('normalizes missing, blank and lowercase countries', function (): void {
    StatsFixtures::download($this->version, '2026-09-17 10:00:00', null);
    StatsFixtures::download($this->version, '2026-09-17 10:00:00', '');
    StatsFixtures::download($this->version, '2026-09-17 10:00:00', 'de');
    StatsFixtures::download($this->version, '2026-09-17 10:00:00', 'DE');

    $rows = collect($this->collector->forDay(StatsSubject::Mod, $this->day))->sortBy('country_code')->pluck('downloads', 'country_code')->all();

    expect($rows)->toBe(['DE' => 2, 'XX' => 2]);
});

it('ignores other events and other visitable types', function (): void {
    $mod = Mod::factory()->create();

    DB::table('tracking_events')->insert([
        [
            'event_name' => TrackingEventType::MOD_EDIT->value,
            'visitable_type' => $this->version->getMorphClass(),
            'visitable_id' => $this->version->id,
            'is_moderation_action' => false,
            'created_at' => '2026-09-17 10:00:00',
            'updated_at' => '2026-09-17 10:00:00',
        ],
        [
            'event_name' => TrackingEventType::MOD_DOWNLOAD->value,
            'visitable_type' => $mod->getMorphClass(),
            'visitable_id' => $this->version->id,
            'is_moderation_action' => false,
            'created_at' => '2026-09-17 10:00:00',
            'updated_at' => '2026-09-17 10:00:00',
        ],
    ]);

    expect($this->collector->forDay(StatsSubject::Mod, $this->day))->toBeEmpty();
});

it('groups day downloads by SPT line from the tracking event', function (): void {
    StatsFixtures::download($this->version, '2026-09-17 10:00:00', 'DE', 2, 4);
    StatsFixtures::download($this->version, '2026-09-17 11:00:00', 'DE', 1, 3);
    StatsFixtures::download($this->version, '2026-09-17 12:00:00', 'US', 1, 4);

    $rows = collect($this->collector->forDay(StatsSubject::Mod, $this->day))->sortBy(['spt_line', 'country_code'])->values()->all();

    expect($rows)->toBe([
        ['version_id' => $this->version->id, 'subject_id' => $this->version->mod_id, 'country_code' => 'DE', 'spt_line' => 3, 'downloads' => 1],
        ['version_id' => $this->version->id, 'subject_id' => $this->version->mod_id, 'country_code' => 'DE', 'spt_line' => 4, 'downloads' => 2],
        ['version_id' => $this->version->id, 'subject_id' => $this->version->mod_id, 'country_code' => 'US', 'spt_line' => 4, 'downloads' => 1],
    ]);
});

it('falls back to the default build line for events without one', function (): void {
    $this->version->defaultBuild->sptVersions()->sync([SptVersion::factory()->create(['version' => '4.1.0'])->id]);
    StatsFixtures::download($this->version, '2026-09-17 10:00:00', 'DE', 2);
    StatsFixtures::download($this->version, '2026-09-17 11:00:00', 'DE', 1, 3);

    $rows = collect($this->collector->forDay(StatsSubject::Mod, $this->day))->sortBy('spt_line')->pluck('downloads', 'spt_line')->all();

    expect($rows)->toBe([3 => 1, 4 => 2]);
});

it('counts addon downloads without mixing in a mod that shares the ID', function (): void {
    $addonVersion = AddonVersion::factory()->create(['id' => $this->version->id]);
    StatsFixtures::download($this->version, '2026-09-17 10:00:00', 'DE', 2, 4);
    StatsFixtures::download($addonVersion, '2026-09-17 10:00:00', 'de', 3);
    StatsFixtures::download($addonVersion, '2026-09-18 00:00:00', 'DE');

    expect($this->collector->forDay(StatsSubject::Addon, $this->day))->toBe([
        ['version_id' => $addonVersion->id, 'subject_id' => $addonVersion->addon_id, 'country_code' => 'DE', 'spt_line' => null, 'downloads' => 3],
    ])->and(array_column($this->collector->forDay(StatsSubject::Mod, $this->day), 'downloads'))->toBe([2]);
});
