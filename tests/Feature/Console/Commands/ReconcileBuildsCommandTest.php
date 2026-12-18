<?php

declare(strict_types=1);

use App\Enums\VerificationStatus;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\VerificationResult;
use App\Models\VirusTotalLink;
use App\Services\ModVersionBuildService;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    config()->set('verification.auto_enabled', false);
});

function singleBuildVersion(): ModVersion
{
    return ModVersion::factory()->for(Mod::factory())->create(['published_at' => now()->subDay()]);
}

function rewriteVersionLikeOldCode(ModVersion $version): void
{
    DB::table('mod_versions')->where('id', $version->id)->update([
        'link' => 'https://example.com/old-code.7z',
        'spt_version_constraint' => '~3.9.0',
        'downloads' => 42,
    ]);
    DB::table('virus_total_links')->where('linkable_type', ModVersion::class)->where('linkable_id', $version->id)->delete();
    DB::table('virus_total_links')->insert([
        'linkable_type' => ModVersion::class,
        'linkable_id' => $version->id,
        'url' => 'https://www.virustotal.com/gui/file/old-code',
        'label' => 'Old code',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('creates a build for a version written by old code', function (): void {
    $version = singleBuildVersion();
    DB::table('mod_version_builds')->where('mod_version_id', $version->id)->delete();
    rewriteVersionLikeOldCode($version);

    $result = resolve(ModVersionBuildService::class)->reconcile();

    $build = ModVersionBuild::query()->where('mod_version_id', $version->id)->sole();

    expect($result['created'])->toBe(1)
        ->and($build->link)->toBe('https://example.com/old-code.7z')
        ->and($build->spt_version_constraint)->toBe('~3.9.0')
        ->and($build->downloads)->toBe(42)
        ->and($build->virusTotalLinks()->pluck('url')->all())->toBe(['https://www.virustotal.com/gui/file/old-code']);
});

it('pulls back old-code edits to a single-build version', function (): void {
    $version = singleBuildVersion();
    rewriteVersionLikeOldCode($version);

    $result = resolve(ModVersionBuildService::class)->reconcile();

    $build = $version->builds()->sole();

    expect($result)->toBe(['created' => 0, 'pulled' => 1, 'attached' => 0])
        ->and($build->link)->toBe('https://example.com/old-code.7z')
        ->and($build->spt_version_constraint)->toBe('~3.9.0')
        ->and($build->downloads)->toBe(42)
        ->and($build->virusTotalLinks()->pluck('url')->all())->toBe(['https://www.virustotal.com/gui/file/old-code']);
});

it('leaves multi-build versions alone', function (): void {
    $version = singleBuildVersion();
    $first = $version->builds()->sole();
    $second = ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => '~4.0.0']);
    $linksBefore = VirusTotalLink::query()->where('linkable_type', ModVersionBuild::class)->count();
    $firstLink = $first->link;

    DB::table('mod_versions')->where('id', $version->id)->update(['link' => 'https://example.com/old-code.7z']);

    $result = resolve(ModVersionBuildService::class)->reconcile();

    expect($result)->toBe(['created' => 0, 'pulled' => 0, 'attached' => 0])
        ->and($first->refresh()->link)->toBe($firstLink)
        ->and($second->virusTotalLinks()->count())->toBe(0)
        ->and(VirusTotalLink::query()->where('linkable_type', ModVersionBuild::class)->count())->toBe($linksBefore);
});

it('attaches build-less verification results and copies their status', function (): void {
    $version = singleBuildVersion();
    $build = $version->builds()->sole();
    $result = VerificationResult::factory()->forBuild($build)->passed()->create();
    DB::table('verification_results')->where('id', $result->id)->update(['mod_version_build_id' => null]);

    $counts = resolve(ModVersionBuildService::class)->reconcile();

    expect($counts['attached'])->toBe(1)
        ->and($result->refresh()->mod_version_build_id)->toBe($build->id)
        ->and($build->refresh()->verification_status)->toBe(VerificationStatus::Passed)
        ->and($version->refresh()->verification_status)->toBe(VerificationStatus::Passed);
});

it('attaches results of a version whose builds are all disabled to its oldest build', function (): void {
    $version = singleBuildVersion();
    $build = $version->builds()->sole();
    $build->update(['disabled' => true]);

    $result = VerificationResult::factory()->forBuild($build)->passed()->create();
    DB::table('verification_results')->where('id', $result->id)->update(['mod_version_build_id' => null]);

    $counts = resolve(ModVersionBuildService::class)->reconcile();

    expect($counts['attached'])->toBe(1)
        ->and($result->refresh()->mod_version_build_id)->toBe($build->id)
        ->and($build->refresh()->verification_status)->toBe(VerificationStatus::Passed);
});

it('is idempotent', function (): void {
    $service = resolve(ModVersionBuildService::class);

    $buildless = singleBuildVersion();
    DB::table('mod_version_builds')->where('mod_version_id', $buildless->id)->delete();

    $edited = singleBuildVersion();
    rewriteVersionLikeOldCode($edited);

    $withResult = singleBuildVersion();
    $result = VerificationResult::factory()->forBuild($withResult->builds()->sole())->passed()->create();
    DB::table('verification_results')->where('id', $result->id)->update(['mod_version_build_id' => null]);

    $disabled = singleBuildVersion();
    $disabledBuild = $disabled->builds()->sole();
    $disabledBuild->update(['disabled' => true]);

    $disabledResult = VerificationResult::factory()->forBuild($disabledBuild)->passed()->create();
    DB::table('verification_results')->where('id', $disabledResult->id)->update(['mod_version_build_id' => null]);

    $multi = singleBuildVersion();
    ModVersionBuild::factory()->for($multi, 'modVersion')->create(['spt_version_constraint' => '~4.0.0']);

    expect($service->reconcile())->toBe(['created' => 1, 'pulled' => 1, 'attached' => 2])
        ->and($service->reconcile())->toBe(['created' => 0, 'pulled' => 0, 'attached' => 0]);
});

it('prints the counts', function (): void {
    $this->artisan('app:reconcile-builds')
        ->expectsOutputToContain('Created 0 builds, copied old-code edits onto 0 builds, attached 0')
        ->assertSuccessful();
});
