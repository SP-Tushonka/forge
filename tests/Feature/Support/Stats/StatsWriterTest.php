<?php

declare(strict_types=1);

use App\Enums\StatsSource;
use App\Enums\StatsSubject;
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
use App\Support\Stats\StatsWriter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-09-18 12:00:00', 'UTC'));
    $this->writer = new StatsWriter;
    $this->day = CarbonImmutable::parse('2026-09-17', 'UTC');
    $this->version = ModVersion::factory()->create();
    $this->modId = $this->version->mod_id;
    $this->rows = [
        ['version_id' => $this->version->id, 'subject_id' => $this->modId, 'country_code' => 'DE', 'spt_line' => 4, 'downloads' => 3],
        ['version_id' => $this->version->id, 'subject_id' => $this->modId, 'country_code' => 'US', 'spt_line' => 3, 'downloads' => 2],
    ];
});

it('writes all three tables from one set of download rows', function (): void {
    expect($this->writer->writeDownloads(StatsSubject::Mod, $this->day, $this->rows))->toBeTrue()
        ->and(ModDailyStat::query()->sole()->only(['mod_id', 'downloads', 'views']))->toBe(['mod_id' => $this->modId, 'downloads' => 5, 'views' => 0])
        ->and(ModVersionDailyDownload::query()->sole()->downloads)->toBe(5)
        ->and(ModCountryDailyDownload::query()->orderBy('country_code')->pluck('downloads', 'country_code')->all())->toBe(['DE' => 3, 'US' => 2])
        ->and(ModSptLineDailyDownload::query()->orderBy('spt_line')->pluck('downloads', 'spt_line')->all())->toBe([3 => 2, 4 => 3]);
});

it('writes nothing when the counts have not changed', function (): void {
    $this->writer->writeDownloads(StatsSubject::Mod, $this->day, $this->rows);
    $this->travel(15)->minutes();

    expect($this->writer->writeDownloads(StatsSubject::Mod, $this->day, $this->rows))->toBeFalse()
        ->and(ModDailyStat::query()->sole()->updated_at?->toDateTimeString())->toBe('2026-09-18 12:00:00');
});

it('updates only the rows whose count changed', function (): void {
    $this->writer->writeDownloads(StatsSubject::Mod, $this->day, $this->rows);
    $this->travel(15)->minutes();

    $this->rows[1]['downloads'] = 4;
    expect($this->writer->writeDownloads(StatsSubject::Mod, $this->day, $this->rows))->toBeTrue();

    $countries = ModCountryDailyDownload::all()->keyBy('country_code');
    expect($countries['US']->downloads)->toBe(4)
        ->and($countries['DE']->updated_at?->toDateTimeString())->toBe('2026-09-18 12:00:00')
        ->and(ModDailyStat::query()->sole()->downloads)->toBe(7);
});

it('removes rows the source no longer reports and keeps the other column', function (): void {
    $this->writer->writeDownloads(StatsSubject::Mod, $this->day, $this->rows);
    $this->writer->writeViews(StatsSubject::Mod, $this->day, [$this->modId => 40]);

    expect($this->writer->writeDownloads(StatsSubject::Mod, $this->day, []))->toBeTrue()
        ->and(ModVersionDailyDownload::query()->count())->toBe(0)
        ->and(ModCountryDailyDownload::query()->count())->toBe(0)
        ->and(ModDailyStat::query()->sole()->only(['downloads', 'views']))->toBe(['downloads' => 0, 'views' => 40]);
});

it('deletes a mod row once both of its counts are zero', function (): void {
    $this->writer->writeViews(StatsSubject::Mod, $this->day, [$this->modId => 40]);

    $this->writer->writeViews(StatsSubject::Mod, $this->day, []);

    expect(ModDailyStat::query()->count())->toBe(0);
});

it('writes views without touching downloads', function (): void {
    $this->writer->writeDownloads(StatsSubject::Mod, $this->day, $this->rows);

    expect($this->writer->writeViews(StatsSubject::Mod, $this->day, [$this->modId => 12]))->toBeTrue()
        ->and(ModDailyStat::query()->sole()->only(['downloads', 'views']))->toBe(['downloads' => 5, 'views' => 12]);
});

it('drops counts for mods that no longer exist', function (): void {
    $known = Mod::factory()->create();

    expect($this->writer->knownOnly(StatsSubject::Mod, [$known->id => 3, 999_999 => 8]))->toBe([$known->id => 3]);
});

it('totals a source for a day', function (): void {
    $this->writer->writeDownloads(StatsSubject::Mod, $this->day, $this->rows);

    expect($this->writer->storedTotal(StatsSubject::Mod, $this->day, StatsSource::Downloads))->toBe(5)
        ->and($this->writer->storedTotal(StatsSubject::Mod, $this->day, StatsSource::Views))->toBe(0);
});

it('writes and prunes SPT line daily rows, removing stale ones', function (): void {
    $this->writer->writeDownloads(StatsSubject::Mod, $this->day, $this->rows);
    $this->travel(15)->minutes();

    $this->rows[0]['spt_line'] = 3;
    $this->rows[0]['downloads'] = 1;
    expect($this->writer->writeDownloads(StatsSubject::Mod, $this->day, $this->rows))->toBeTrue()
        ->and(ModSptLineDailyDownload::query()->sole()->only(['mod_id', 'spt_line', 'downloads']))->toBe(['mod_id' => $this->modId, 'spt_line' => 3, 'downloads' => 3])
        ->and($this->writer->writeDownloads(StatsSubject::Mod, $this->day, []))->toBeTrue()
        ->and(ModSptLineDailyDownload::query()->count())->toBe(0);
});

it('writes addon rows to the addon tables only, and removes stale ones', function (): void {
    $version = AddonVersion::factory()->create();
    $rows = [
        ['version_id' => $version->id, 'subject_id' => $version->addon_id, 'country_code' => 'DE', 'spt_line' => null, 'downloads' => 3],
        ['version_id' => $version->id, 'subject_id' => $version->addon_id, 'country_code' => 'US', 'spt_line' => null, 'downloads' => 2],
    ];

    expect($this->writer->writeDownloads(StatsSubject::Addon, $this->day, $rows))->toBeTrue()
        ->and($this->writer->writeDownloads(StatsSubject::Addon, $this->day, $rows))->toBeFalse()
        ->and($this->writer->writeViews(StatsSubject::Addon, $this->day, [$version->addon_id => 9]))->toBeTrue()
        ->and(AddonDailyStat::query()->sole()->only(['addon_id', 'downloads', 'views']))->toBe(['addon_id' => $version->addon_id, 'downloads' => 5, 'views' => 9])
        ->and(AddonVersionDailyDownload::query()->sole()->only(['addon_version_id', 'addon_id', 'downloads']))->toBe(['addon_version_id' => $version->id, 'addon_id' => $version->addon_id, 'downloads' => 5])
        ->and(AddonCountryDailyDownload::query()->orderBy('country_code')->pluck('downloads', 'country_code')->all())->toBe(['DE' => 3, 'US' => 2])
        ->and($this->writer->storedTotal(StatsSubject::Addon, $this->day, StatsSource::Downloads))->toBe(5);

    foreach ([ModDailyStat::class, ModVersionDailyDownload::class, ModCountryDailyDownload::class, ModSptLineDailyDownload::class] as $model) {
        expect($model::query()->count())->toBe(0);
    }

    expect($this->writer->writeDownloads(StatsSubject::Addon, $this->day, [$rows[0]]))->toBeTrue()
        ->and(AddonCountryDailyDownload::query()->sole()->country_code)->toBe('DE');
});
