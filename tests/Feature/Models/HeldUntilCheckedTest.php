<?php

declare(strict_types=1);

use App\Enums\VerificationStatus;
use App\Enums\VerificationTrigger;
use App\Models\AddonVersion;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\SptVersion;
use App\Models\User;
use App\Models\VerificationResult;

it('counts an active check as a lock for an hour', function (): void {
    $build = ModVersionBuild::factory()->create();
    $addonVersion = AddonVersion::factory()->create();
    VerificationResult::factory()->forBuild($build)->create();
    VerificationResult::factory()->forAddonVersion($addonVersion)->running()->create();

    expect($build->isBeingChecked())->toBeTrue()
        ->and($build->modVersion->isBeingChecked())->toBeTrue()
        ->and($addonVersion->isBeingChecked())->toBeTrue();

    $this->travel(61)->minutes();

    expect($build->isBeingChecked())->toBeFalse()
        ->and($build->modVersion->isBeingChecked())->toBeFalse()
        ->and($addonVersion->isBeingChecked())->toBeFalse();
});

it('does not lock once the check has finished', function (VerificationStatus $status): void {
    $build = ModVersionBuild::factory()->held()->create();
    VerificationResult::factory()->forBuild($build)->create(['status' => $status]);

    expect($build->isBeingChecked())->toBeFalse();
})->with([
    'passed' => [VerificationStatus::Passed],
    'failed' => [VerificationStatus::Failed],
    'errored' => [VerificationStatus::Error],
]);

it('does not lock a live build during a background re-check', function (VerificationTrigger $trigger): void {
    $build = ModVersionBuild::factory()->create();
    VerificationResult::factory()->forBuild($build)->create(['trigger' => $trigger]);

    expect($build->isBeingChecked())->toBeFalse();
})->with([
    'checks updated' => [VerificationTrigger::ChecksUpdated],
    'retry' => [VerificationTrigger::Retry],
]);

it('locks a held build whatever started its check', function (): void {
    $build = ModVersionBuild::factory()->held()->create();
    VerificationResult::factory()->forBuild($build)->create(['trigger' => VerificationTrigger::Retry]);

    expect($build->isBeingChecked())->toBeTrue();
});

it('never locks staff out', function (): void {
    $version = ModVersion::factory()->create();
    $build = $version->builds()->sole();
    VerificationResult::factory()->forBuild($build)->create();
    $moderator = User::factory()->moderator()->create();
    $owner = $version->mod->owner;

    expect($build->isLockedFor($moderator))->toBeFalse()
        ->and($build->isLockedFor($owner))->toBeTrue()
        ->and($version->isLockedFor($moderator))->toBeFalse()
        ->and($version->isLockedFor($owner))->toBeTrue();
});

it('reads the folder rules from the range', function (string $constraint, string $generation): void {
    expect(new ModVersionBuild(['spt_version_constraint' => $constraint])->sptGeneration())->toBe($generation);
})->with([
    'SPT 4.0' => ['~4.0.0', '4.0'],
    'SPT 4.1' => ['~4.1.0', '4.1'],
    'both' => ['>=4.0.0 <4.2.0', 'mixed'],
    'SPT 3' => ['~3.11.0', 'unknown'],
]);

it('leaves held builds out of the visible ones', function (): void {
    $version = ModVersion::factory()->create(['spt_version_constraint' => '']);
    $live = $version->builds()->sole();
    $held = ModVersionBuild::factory()->held()->legacy()->for($version, 'modVersion')->create();

    expect($version->visibleBuilds()->pluck('id')->all())->toBe([$live->id])
        ->and($live->isVisible())->toBeTrue()
        ->and($held->isVisible())->toBeFalse();
});

it('does not count a held version as publicly visible', function (string $constraint): void {
    SptVersion::factory()->create(['version' => '4.0.13']);
    $mod = Mod::factory()->create(['disabled' => false, 'published_at' => now()->subDay()]);
    $version = ModVersion::factory()->for($mod)->create([
        'spt_version_constraint' => $constraint,
        'published_at' => now()->subDay(),
    ]);

    // Staff skip PublishedScope, which would hide the held version by itself.
    $this->actingAs(User::factory()->moderator()->create());

    expect($mod->isPubliclyVisible())->toBeTrue();

    $version->updateQuietly(['held_at' => now()]);

    expect($mod->isPubliclyVisible())->toBeFalse()
        ->and($version->isPubliclyVisible())->toBeFalse()
        ->and($version->isLegacyPubliclyVisible())->toBeFalse();
})->with([
    'with an SPT range' => ['~4.0.0'],
    'legacy' => [''],
]);
