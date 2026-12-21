<?php

declare(strict_types=1);

use App\Models\Addon;
use App\Models\AddonCountryDailyDownload;
use App\Models\AddonDailyStat;
use App\Models\AddonVersion;
use App\Models\AddonVersionDailyDownload;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();
});

it("deletes an addon's stats together with the addon", function (): void {
    $addon = Addon::factory()->create();
    $version = AddonVersion::factory()->for($addon)->create();

    AddonDailyStat::factory()->create(['addon_id' => $addon->id, 'date' => '2026-09-18']);
    AddonVersionDailyDownload::factory()->create(['addon_version_id' => $version->id, 'addon_id' => $addon->id, 'date' => '2026-09-18']);
    AddonCountryDailyDownload::factory()->create(['addon_id' => $addon->id, 'date' => '2026-09-18', 'country_code' => 'DE']);

    $addon->delete();

    expect(AddonDailyStat::query()->count())->toBe(0)
        ->and(AddonVersionDailyDownload::query()->count())->toBe(0)
        ->and(AddonCountryDailyDownload::query()->count())->toBe(0);
});

it("deletes a version's stats together with the version", function (): void {
    $version = AddonVersion::factory()->create();
    AddonVersionDailyDownload::factory()->create(['addon_version_id' => $version->id, 'addon_id' => $version->addon_id, 'date' => '2026-09-18']);

    $version->delete();

    expect(AddonVersionDailyDownload::query()->count())->toBe(0);
});

it('allows one row per addon and day', function (): void {
    $addon = Addon::factory()->create();
    AddonDailyStat::factory()->create(['addon_id' => $addon->id, 'date' => '2026-09-18']);

    AddonDailyStat::factory()->create(['addon_id' => $addon->id, 'date' => '2026-09-18']);
})->throws(UniqueConstraintViolationException::class);

it('casts counts to integers and keeps the date as a plain day', function (): void {
    $stat = AddonDailyStat::factory()->create(['date' => '2026-09-18', 'downloads' => 5, 'views' => 7])->fresh();

    expect($stat->downloads)->toBe(5)
        ->and($stat->views)->toBe(7)
        ->and($stat->date)->toBe('2026-09-18');
});
