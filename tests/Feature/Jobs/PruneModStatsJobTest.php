<?php

declare(strict_types=1);

use App\Jobs\PruneModStatsJob;
use App\Models\AddonCountryDailyDownload;
use App\Models\AddonDailyStat;
use App\Models\AddonVersion;
use App\Models\AddonVersionDailyDownload;
use App\Models\ModCountryDailyDownload;
use App\Models\ModDailyStat;
use App\Models\ModSptLineDailyDownload;
use App\Models\ModVersion;
use App\Models\ModVersionDailyDownload;
use App\Models\SiteDailyStat;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;

it('deletes rows older than the retention window from the seven per-mod tables and keeps the site totals', function (): void {
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-09-18 12:00:00', 'UTC'));
    $version = ModVersion::factory()->create();
    $addonVersion = AddonVersion::factory()->create();
    $oldest = CarbonImmutable::now('UTC')->startOfDay()->subDays(PruneModStatsJob::RETENTION_DAYS);

    foreach ([$oldest->subDay(), $oldest] as $day) {
        $date = $day->toDateString();
        ModDailyStat::factory()->create(['mod_id' => $version->mod_id, 'date' => $date]);
        ModVersionDailyDownload::factory()->create(['mod_version_id' => $version->id, 'mod_id' => $version->mod_id, 'date' => $date]);
        ModCountryDailyDownload::factory()->create(['mod_id' => $version->mod_id, 'date' => $date, 'country_code' => 'DE']);
        ModSptLineDailyDownload::query()->forceCreate(['mod_id' => $version->mod_id, 'date' => $date, 'spt_line' => 4, 'downloads' => 5]);
        AddonDailyStat::factory()->create(['addon_id' => $addonVersion->addon_id, 'date' => $date]);
        AddonVersionDailyDownload::factory()->create(['addon_version_id' => $addonVersion->id, 'date' => $date]);
        AddonCountryDailyDownload::factory()->create(['addon_id' => $addonVersion->addon_id, 'date' => $date, 'country_code' => 'DE']);
    }

    SiteDailyStat::factory()->create(['date' => '2020-11-28']);

    (new PruneModStatsJob)->handle();

    $models = [
        ModDailyStat::class, ModVersionDailyDownload::class, ModCountryDailyDownload::class, ModSptLineDailyDownload::class,
        AddonDailyStat::class, AddonVersionDailyDownload::class, AddonCountryDailyDownload::class,
    ];

    foreach ($models as $model) {
        expect($model::query()->pluck('date')->all())->toBe([$oldest->toDateString()]);
    }

    expect(SiteDailyStat::query()->pluck('date')->all())->toBe(['2020-11-28']);
});
