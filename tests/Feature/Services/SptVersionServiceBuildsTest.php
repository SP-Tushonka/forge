<?php

declare(strict_types=1);

use App\Enums\VerificationStatus;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\SptVersion;
use App\Models\User;
use App\Services\ModVersionBuildService;
use App\Services\SptVersionService;
use Illuminate\Support\Facades\DB;

/**
 * @return array<int, bool> pinned_to_spt_publish keyed by SPT version id
 */
function versionPivot(ModVersion $version): array
{
    return DB::table('mod_version_spt_version')
        ->where('mod_version_id', $version->id)
        ->orderBy('spt_version_id')
        ->pluck('pinned_to_spt_publish', 'spt_version_id')
        ->map(fn (mixed $pinned): bool => (bool) $pinned)
        ->all();
}

/**
 * @return array<int, int>
 */
function buildPivot(ModVersionBuild $build): array
{
    return DB::table('mod_version_build_spt_version')
        ->where('mod_version_build_id', $build->id)
        ->orderBy('spt_version_id')
        ->pluck('spt_version_id')
        ->all();
}

it('links a version to the union of its enabled builds SPT versions', function (): void {
    $spt311 = SptVersion::factory()->create(['version' => '3.11.4']);
    $spt40 = SptVersion::factory()->create(['version' => '4.0.13']);
    SptVersion::factory()->create(['version' => '4.1.0']);

    $version = ModVersion::factory()->create(['spt_version_constraint' => '~3.11.0']);
    $first = $version->builds()->sole();
    $second = ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => '~4.0.0']);

    expect(buildPivot($first))->toBe([$spt311->id])
        ->and(buildPivot($second))->toBe([$spt40->id])
        ->and(versionPivot($version))->toBe([$spt311->id => false, $spt40->id => false]);
});

it('drops a disabled build SPT versions from the version pivot', function (): void {
    $spt311 = SptVersion::factory()->create(['version' => '3.11.4']);
    $spt40 = SptVersion::factory()->create(['version' => '4.0.13']);

    $version = ModVersion::factory()->create(['spt_version_constraint' => '~3.11.0']);
    $second = ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => '~4.0.0']);

    $second->update(['disabled' => true]);

    expect(versionPivot($version))->toBe([$spt311->id => false])
        ->and(buildPivot($second))->toBe([$spt40->id]);
});

it('keeps pinned rows when a build is added', function (): void {
    $spt42 = SptVersion::factory()->unpublished()->create(['version' => '4.2.0']);
    $spt50 = SptVersion::factory()->unpublished()->create(['version' => '5.0.0']);

    $version = ModVersion::factory()->create(['spt_version_constraint' => '~4.2.0', 'published_at' => null]);
    $version->sptVersions()->updateExistingPivot($spt42->id, ['pinned_to_spt_publish' => true]);

    ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => '~5.0.0']);

    expect(versionPivot($version))->toBe([$spt42->id => true, $spt50->id => false]);
});

it('adds a newly published SPT version to build pivots and the union on resolveAll', function (): void {
    $spt40 = SptVersion::factory()->create(['version' => '4.0.13']);
    $version = ModVersion::factory()->create(['spt_version_constraint' => '~4.0.0', 'published_at' => now()->subDay()]);
    $build = $version->builds()->sole();

    $this->withoutDefer();
    $released = SptVersion::factory()->create(['version' => '4.0.14']);

    expect(buildPivot($build))->toBe([$spt40->id, $released->id])
        ->and(versionPivot($version))->toBe([$spt40->id => false, $released->id => false]);
});

it('never drops pinned rows of an unpublished pinned version during resolveAll', function (): void {
    $spt42 = SptVersion::factory()->scheduled()->create(['version' => '4.2.0']);
    $pinnedVersion = ModVersion::factory()->create(['spt_version_constraint' => '~4.2.0', 'published_at' => null]);
    $pinnedVersion->sptVersions()->updateExistingPivot($spt42->id, ['pinned_to_spt_publish' => true]);
    $publishedVersion = ModVersion::factory()->create(['spt_version_constraint' => '~4.1.0', 'published_at' => now()->subDay()]);

    $this->withoutDefer();
    $spt41 = SptVersion::factory()->create(['version' => '4.1.0']);

    expect(versionPivot($pinnedVersion))->toBe([$spt42->id => true])
        ->and(versionPivot($publishedVersion))->toBe([$spt41->id => false]);
});

it('dual-writes default build link, size, status and the joined range to the version', function (): void {
    $this->freezeSecond();

    $version = ModVersion::factory()->create([
        'spt_version_constraint' => '^3.11.0',
        'link' => 'https://example.com/spt3.7z',
        'content_length' => 1000,
    ]);
    $first = $version->builds()->sole();
    $second = ModVersionBuild::factory()->for($version, 'modVersion')->create([
        'spt_version_constraint' => '~4.1.0',
        'link' => 'https://example.com/spt4.7z',
        'content_length' => 2000,
    ]);

    $first->update(['verification_status' => VerificationStatus::Passed, 'last_verified_at' => now()]);

    expect($version->refresh())
        ->link->toBe('https://example.com/spt3.7z')
        ->content_length->toBe(1000)
        ->verification_status->toBe(VerificationStatus::Passed)
        ->last_verified_at->toEqual(now())
        ->spt_version_constraint->toBe('^3.11.0 || ~4.1.0');

    $first->update(['disabled' => true]);

    expect($version->refresh())
        ->link->toBe($second->link)
        ->content_length->toBe(2000)
        ->verification_status->toBeNull()
        ->spt_version_constraint->toBe('~4.1.0');
});

it('falls back to the default build range when the joined range overflows the legacy column', function (): void {
    $range = fn (int $major): string => implode(' || ', array_map(
        fn (int $patch): string => sprintf('>=%d.0.%d <%d.0.%d', $major, $patch, $major, $patch + 1),
        [0, 2, 4, 6],
    ));

    $version = ModVersion::factory()->create(['spt_version_constraint' => $range(1)]);

    foreach ([2, 3, 4] as $major) {
        ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => $range($major)]);
    }

    expect($version->refresh()->spt_version_constraint)->toBe($range(1));
});

it('leaves matching version VirusTotal rows untouched', function (): void {
    $version = ModVersion::factory()->create();
    $ids = $version->virusTotalLinks()->pluck('id')->all();

    resolve(ModVersionBuildService::class)->syncLegacyColumns($version);

    expect($ids)->toHaveCount(1)
        ->and($version->virusTotalLinks()->pluck('id')->all())->toBe($ids);
});

it('mirrors the default build VirusTotal links onto the version', function (): void {
    $version = ModVersion::factory()->withoutVirusTotalLinks()->create();
    $first = $version->builds()->sole();
    $second = ModVersionBuild::factory()->for($version, 'modVersion')->create();

    $first->virusTotalLinks()->createMany([
        ['url' => 'https://www.virustotal.com/gui/file/aaa', 'label' => 'Client'],
        ['url' => 'https://www.virustotal.com/gui/file/bbb', 'label' => 'Server'],
    ]);
    $second->virusTotalLinks()->create(['url' => 'https://www.virustotal.com/gui/file/ccc', 'label' => '']);

    resolve(ModVersionBuildService::class)->syncLegacyColumns($version);

    expect($version->virusTotalLinks()->get()->map->only(['url', 'label'])->all())->toBe([
        ['url' => 'https://www.virustotal.com/gui/file/aaa', 'label' => 'Client'],
        ['url' => 'https://www.virustotal.com/gui/file/bbb', 'label' => 'Server'],
    ]);
});

it('moves latest_build_at only when a late build is released', function (): void {
    $this->freezeSecond();

    SptVersion::factory()->create(['version' => '4.0.13']);
    $spt50 = SptVersion::factory()->unpublished()->create(['version' => '5.0.0']);

    $version = ModVersion::factory()->create([
        'spt_version_constraint' => '~4.0.0',
        'published_at' => now()->subMonth(),
        'created_at' => now()->subMonth(),
    ]);

    expect($version->refresh()->latest_build_at->toDateTimeString())->toBe(now()->subMonth()->toDateTimeString());

    $lateBuild = ModVersionBuild::factory()->for($version, 'modVersion')->create([
        'spt_version_constraint' => '~5.0.0',
        'created_at' => now()->subWeek(),
    ]);

    expect($version->refresh()->latest_build_at->toDateTimeString())->toBe(now()->subMonth()->toDateTimeString());

    $this->withoutDefer();
    $spt50->update(['publish_date' => now()->subMinute()]);

    expect($version->refresh()->latest_build_at->toDateTimeString())->toBe($lateBuild->created_at->toDateTimeString());
});

it('leaves held builds out of the version list', function (): void {
    $spt40 = SptVersion::factory()->create(['version' => '4.0.13']);
    $spt41 = SptVersion::factory()->create(['version' => '4.1.0']);

    $version = ModVersion::factory()->create(['spt_version_constraint' => '~4.0.0']);
    $held = ModVersionBuild::factory()->held()->for($version, 'modVersion')->create(['spt_version_constraint' => '~4.1.0']);

    expect(versionPivot($version))->toBe([$spt40->id => false])
        ->and(buildPivot($held))->toBe([$spt41->id])
        ->and($version->refresh()->held_at)->toBeNull();
});

it('marks a version held when every enabled build is held', function (): void {
    $this->freezeSecond();

    $version = ModVersion::factory()->create(['spt_version_constraint' => '~4.0.0']);
    $first = $version->builds()->sole();
    $first->update(['held_at' => now()->subHour()]);
    ModVersionBuild::factory()->held()->for($version, 'modVersion')->create();
    ModVersionBuild::factory()->disabled()->for($version, 'modVersion')->create();

    expect($version->refresh()->held_at)->toEqual(now()->subHour());

    $first->update(['held_at' => null]);

    expect($version->refresh()->held_at)->toBeNull();
});

it('does not list a held build again when every version is re-resolved', function (): void {
    $spt40 = SptVersion::factory()->create(['version' => '4.0.13']);
    $version = ModVersion::factory()->create(['spt_version_constraint' => '~4.0.0', 'published_at' => now()->subDay()]);
    $build = $version->builds()->sole();
    $build->update(['held_at' => now()]);

    // For guests PublishedScope already keeps resolveAll() away from held versions.
    $this->actingAs(User::factory()->moderator()->create());
    $this->withoutDefer();
    $released = SptVersion::factory()->create(['version' => '4.0.14']);

    expect(buildPivot($build))->toBe([$spt40->id, $released->id])
        ->and(versionPivot($version))->toBeEmpty();
});

it('keeps a pinned SPT row while the build is held', function (): void {
    $pinned = SptVersion::factory()->scheduled()->create(['version' => '4.2.0']);
    SptVersion::factory()->scheduled()->create(['version' => '4.2.1']);

    $version = ModVersion::factory()->create(['spt_version_constraint' => '~4.2.0', 'published_at' => null]);
    $version->sptVersions()->updateExistingPivot($pinned->id, ['pinned_to_spt_publish' => true]);

    $version->builds()->sole()->update(['held_at' => now()]);

    expect(versionPivot($version))->toBe([$pinned->id => true]);

    $this->actingAs(User::factory()->moderator()->create());
    resolve(SptVersionService::class)->resolveAll();

    expect(versionPivot($version))->toBe([$pinned->id => true]);

    $version->builds()->sole()->update(['spt_version_constraint' => '~4.1.0']);

    expect(versionPivot($version))->toBeEmpty();
});

it('ignores held builds in latest_build_at and the legacy columns', function (): void {
    $this->freezeSecond();

    SptVersion::factory()->create(['version' => '4.0.13']);
    SptVersion::factory()->create(['version' => '4.1.0']);
    SptVersion::factory()->create(['version' => '4.2.0']);

    $version = ModVersion::factory()->create(['spt_version_constraint' => '~4.0.0', 'created_at' => now()->subMonth()]);
    $version->builds()->sole()->update(['held_at' => now()]);
    $live = ModVersionBuild::factory()->for($version, 'modVersion')->create([
        'spt_version_constraint' => '~4.1.0',
        'created_at' => now()->subWeeks(2),
    ]);
    ModVersionBuild::factory()->held()->for($version, 'modVersion')->create([
        'spt_version_constraint' => '~4.2.0',
        'created_at' => now()->subDay(),
    ]);

    expect($version->refresh())
        ->latest_build_at->toEqual(now()->subWeeks(2))
        ->link->toBe($live->link)
        ->spt_version_constraint->toBe('~4.1.0');
});

it('mirrors the enabled builds onto the legacy columns while all of them are held', function (): void {
    $version = ModVersion::factory()->create(['spt_version_constraint' => '~4.0.0']);
    $first = $version->builds()->sole();
    $first->update(['held_at' => now()]);
    ModVersionBuild::factory()->held()->for($version, 'modVersion')->create(['spt_version_constraint' => '~4.1.0']);
    ModVersionBuild::factory()->disabled()->for($version, 'modVersion')->create(['spt_version_constraint' => '~4.2.0']);

    expect($version->refresh())
        ->link->toBe($first->link)
        ->spt_version_constraint->toBe('~4.0.0 || ~4.1.0');
});
