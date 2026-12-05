<?php

declare(strict_types=1);

use App\Models\License;
use App\Models\Mod;

beforeEach(function (): void {
    $this->customLicense = License::query()->firstOrCreate(['name' => License::CUSTOM_NAME], ['link' => '']);
});

it('clears the flag when the mod is published', function (): void {
    $mod = Mod::factory()->create(['published_at' => null, 'license_unpublished_at' => now()]);

    $mod->published_at = now();
    $mod->save();

    expect($mod->fresh()->license_unpublished_at)->toBeNull();
});

it('keeps the flag while the mod stays unpublished', function (): void {
    $mod = Mod::factory()->create(['published_at' => null, 'license_unpublished_at' => now()]);

    $mod->name = 'Renamed while unpublished';
    $mod->save();

    expect($mod->fresh()->license_unpublished_at)->not->toBeNull();
});

it('awaits a recheck only for an unpublished, flagged, custom-licensed mod', function (bool $flagged, bool $published, bool $custom, bool $expected): void {
    $mod = Mod::factory()->create([
        'license_id' => $custom ? $this->customLicense->id : License::factory()->create(['name' => 'MIT'])->id,
        'published_at' => null,
        'license_unpublished_at' => $flagged ? now() : null,
    ]);

    // Set after creation: saving a published mod would clear the flag before the assertion.
    if ($published) {
        $mod->published_at = now();
    }

    expect($mod->awaitingLicenseRecheck())->toBe($expected);
})->with([
    'flagged, unpublished, custom' => [true, false, true, true],
    'never flagged' => [false, false, true, false],
    'published again' => [true, true, true, false],
    'switched to a normal license' => [true, false, false, false],
]);
