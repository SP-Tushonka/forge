<?php

declare(strict_types=1);

use App\Enums\VerificationTrigger;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\VerificationResult;
use Illuminate\Support\Facades\Queue;

it('re-checks held builds, and leaves live ones alone, when the GUID changes', function (): void {
    $mod = Mod::factory()->unpublished()->create();
    $version = ModVersion::factory()->for($mod)->create(['spt_version_constraint' => '~4.0.0', 'published_at' => null]);
    $live = $version->builds()->sole();
    $held = ModVersionBuild::factory()->held()->for($version, 'modVersion')->create(['spt_version_constraint' => '~4.1.0']);
    ModVersionBuild::factory()->held()->create();

    config()->set('verification.auto_enabled', true);
    Queue::fake();

    $mod->update(['guid' => 'com.example.renamed']);

    expect(VerificationResult::query()->sole())
        ->mod_version_build_id->toBe($held->id)
        ->trigger->toBe(VerificationTrigger::DetailsUpdated)
        ->and($live->fresh()->isHeld())->toBeFalse();
});

it('checks nothing when another detail of the mod changes', function (): void {
    $version = ModVersion::factory()->create();
    ModVersionBuild::factory()->held()->for($version, 'modVersion')->create();

    config()->set('verification.auto_enabled', true);
    Queue::fake();

    $version->mod->update(['teaser' => 'A new teaser']);

    expect(VerificationResult::query()->count())->toBe(0);
});
