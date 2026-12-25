<?php

declare(strict_types=1);

use App\Enums\VerificationStatus;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\SptVersion;
use App\Models\User;
use App\Models\VerificationResult;
use Illuminate\Support\Facades\DB;

it('gives every factory version exactly one matching build', function (): void {
    $version = ModVersion::factory()->create([
        'spt_version_constraint' => '~4.0.0',
        'link' => 'https://example.com/matching.7z',
    ]);

    $build = $version->builds()->sole();
    $virusTotalLink = $version->virusTotalLinks()->sole();

    expect($build->spt_version_constraint)->toBe('~4.0.0')
        ->and($build->link)->toBe('https://example.com/matching.7z')
        ->and($build->virusTotalLinks()->sole()->url)->toBe($virusTotalLink->url);
});

it('resolves the default build to the oldest enabled build', function (): void {
    $version = ModVersion::factory()->create();
    $first = $version->builds()->sole();
    $second = ModVersionBuild::factory()->for($version, 'modVersion')->create();
    ModVersionBuild::factory()->for($version, 'modVersion')->create();

    $first->update(['disabled' => true]);

    expect($version->defaultBuild()->first()->id)->toBe($second->id);

    ModVersionBuild::factory()->for($version, 'modVersion')->create();

    expect($version->defaultBuild()->first()->id)->toBe($second->id);
});

it('labels a build by the newest SPT version it covers', function (): void {
    $low = SptVersion::factory()->create(['version' => '4.1.0']);
    $high = SptVersion::factory()->create(['version' => '4.1.2']);
    $build = ModVersionBuild::factory()->create();
    $build->sptVersions()->sync([$low->id, $high->id]);

    $build = $build->fresh();

    expect($build->label())->toBe('SPT 4.1.2')
        ->and($build->rangeLabel())->toBe('4.1.0 – 4.1.2');
});

it('labels a legacy build Legacy', function (): void {
    $build = ModVersionBuild::factory()->legacy()->create();

    expect($build->isLegacy())->toBeTrue()
        ->and($build->label())->toBe('Legacy')
        ->and($build->rangeLabel())->toBeEmpty();
});

it('hides unreleased-only and disabled builds from players but not from staff', function (): void {
    $published = SptVersion::factory()->create(['version' => '4.1.0']);
    $unreleased = SptVersion::factory()->unpublished()->create(['version' => '5.0.0']);

    $version = ModVersion::factory()->create();
    $releasedBuild = ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => '~4.1.0']);
    $releasedBuild->sptVersions()->sync([$published->id]);
    $unreleasedBuild = ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => '~5.0.0']);
    $unreleasedBuild->sptVersions()->sync([$unreleased->id]);
    $legacyBuild = ModVersionBuild::factory()->legacy()->for($version, 'modVersion')->create();
    $disabledBuild = ModVersionBuild::factory()->disabled()->legacy()->for($version, 'modVersion')->create();

    $ids = [$releasedBuild->id, $unreleasedBuild->id, $legacyBuild->id, $disabledBuild->id];
    $visibleIds = fn (): array => ModVersionBuild::query()->visible()->whereIn('id', $ids)->orderBy('id')->pluck('id')->all();
    $phpVisible = fn (): array => ModVersionBuild::with('latestSptVersion')->whereKey($ids)->orderBy('id')->get()
        ->filter(fn (ModVersionBuild $build): bool => $build->isVisible())->pluck('id')->values()->all();

    expect($visibleIds())->toBe([$releasedBuild->id, $legacyBuild->id])
        ->and($phpVisible())->toBe([$releasedBuild->id, $legacyBuild->id]);

    $this->actingAs(User::factory()->admin()->create());

    expect($visibleIds())->toBe([$releasedBuild->id, $unreleasedBuild->id, $legacyBuild->id])
        ->and($phpVisible())->toBe([$releasedBuild->id, $unreleasedBuild->id, $legacyBuild->id]);
});

it('uses the newest published SPT major as the build line', function (): void {
    $published = SptVersion::factory()->create(['version' => '4.1.0']);
    $unreleased = SptVersion::factory()->unpublished()->create(['version' => '5.0.0']);

    $mixed = ModVersionBuild::factory()->create();
    $mixed->sptVersions()->sync([$published->id, $unreleased->id]);
    $unreleasedOnly = ModVersionBuild::factory()->create();
    $unreleasedOnly->sptVersions()->sync([$unreleased->id]);
    $legacy = ModVersionBuild::factory()->legacy()->create();

    expect($mixed->fresh()->sptLine())->toBe(4)
        ->and($unreleasedOnly->fresh()->sptLine())->toBe(5)
        ->and($legacy->fresh()->sptLine())->toBe(0);
});

it('uses the newest published SPT major and minor as the minor line', function (): void {
    $published = SptVersion::factory()->create(['version' => '4.1.0']);
    $unreleased = SptVersion::factory()->unpublished()->create(['version' => '5.1.0']);

    $mixed = ModVersionBuild::factory()->create();
    $mixed->sptVersions()->sync([$published->id, $unreleased->id]);
    $unreleasedOnly = ModVersionBuild::factory()->create();
    $unreleasedOnly->sptVersions()->sync([$unreleased->id]);
    $legacy = ModVersionBuild::factory()->legacy()->create();

    expect($mixed->sptMinorLine())->toBe(4001)
        ->and($unreleasedOnly->sptMinorLine())->toBe(5001)
        ->and($legacy->sptMinorLine())->toBe(0);
});

it('picks the build covering the newest requested SPT version', function (): void {
    $spt3 = SptVersion::factory()->create(['version' => '3.11.4']);
    $spt4 = SptVersion::factory()->create(['version' => '4.0.13']);

    // The factory's random range could make the first build cover 4.0.13 too.
    $version = ModVersion::factory()->create(['spt_version_constraint' => '~1.0.0']);
    $build3 = ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => '~3.11.0']);
    $build3->sptVersions()->sync([$spt3->id]);
    $build4 = ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => '~4.0.0']);
    $build4->sptVersions()->sync([$spt4->id]);

    $version->load('visibleBuilds.sptVersions');

    expect($version->buildForSptVersions(['3.11.4', '4.0.13'])->id)->toBe($build4->id)
        ->and($version->buildForSptVersions(['3.11.4'])->id)->toBe($build3->id)
        ->and($version->buildForSptVersions(['1.0.0']))->toBeNull();
});

it('increments build, version and mod downloads together', function (): void {
    $mod = Mod::factory()->create();
    $version = ModVersion::factory()->for($mod)->create(['downloads' => 10]);
    $build = ModVersionBuild::factory()->for($version, 'modVersion')->create(['downloads' => 3]);

    $build->incrementDownloads();

    expect($build->downloads)->toBe(4)
        ->and((int) DB::table('mod_versions')->where('id', $version->id)->value('downloads'))->toBe(11)
        ->and((int) DB::table('mods')->where('id', $mod->id)->value('downloads'))->toBe(11);
});

describe('verification eligibility', function (): void {
    it('is eligible when the range can match the minimum SPT version or newer', function (string $constraint): void {
        $build = ModVersionBuild::factory()->create(['spt_version_constraint' => $constraint]);

        expect($build->isEligibleForVerification())->toBeTrue();
    })->with(['~4.0.0', '>=3.0.0']);

    it('is not eligible when the range only matches versions below the minimum', function (): void {
        $build = ModVersionBuild::factory()->create(['spt_version_constraint' => '~3.9.0']);

        expect($build->isEligibleForVerification())->toBeFalse();
    });

    it('is not eligible for a legacy build', function (): void {
        expect(ModVersionBuild::factory()->legacy()->create()->isEligibleForVerification())->toBeFalse();
    });

    it('is not eligible when the mod has no guid', function (): void {
        $version = ModVersion::factory()->for(Mod::factory()->state(['guid' => null]))->create();
        $build = ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => '~4.0.0']);

        expect($build->isEligibleForVerification())->toBeFalse();
    });

    it('respects the configured minimum SPT version', function (): void {
        config()->set('verification.min_spt_version', '5.0.0');

        $build = ModVersionBuild::factory()->create(['spt_version_constraint' => '~4.0.0']);

        expect($build->isEligibleForVerification())->toBeFalse();
    });
});

describe('verification status refresh', function (): void {
    it('refreshes the verification status from the latest completed result, ignoring incomplete runs', function (): void {
        $build = ModVersionBuild::factory()->create();
        VerificationResult::factory()->forBuild($build)->passed()->create();
        VerificationResult::factory()->forBuild($build)->create();

        $build->refreshVerificationStatus();

        expect($build->refresh())
            ->verification_status->toBe(VerificationStatus::Passed)
            ->last_verified_at->not->toBeNull();
    });

    it('refreshes the verification status when the file tree is larger than the database sort buffer', function (): void {
        $build = ModVersionBuild::factory()->create();
        VerificationResult::factory()->forBuild($build)->passed()->oversizedFileTree()->create();

        $build->refreshVerificationStatus();

        expect($build->refresh()->verification_status)->toBe(VerificationStatus::Passed);
    });

    it('clears the verification status when no completed results remain', function (): void {
        $build = ModVersionBuild::factory()->create();
        $build->updateQuietly(['verification_status' => VerificationStatus::Passed, 'last_verified_at' => now()]);

        $build->refreshVerificationStatus();

        expect($build->refresh())
            ->verification_status->toBeNull()
            ->last_verified_at->toBeNull();
    });
});
