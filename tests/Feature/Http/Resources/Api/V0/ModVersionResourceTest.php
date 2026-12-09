<?php

declare(strict_types=1);

use App\Http\Resources\Api\V0\ModVersionResource;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\SptVersion;
use App\Support\Api\V0\QueryBuilder\ModVersionQueryBuilder;

beforeEach(function (): void {
    SptVersion::factory()->state(['version' => '3.8.0'])->create();

    $this->mod = Mod::factory()->create();
    $this->version = ModVersion::factory()->create([
        'mod_id' => $this->mod->id,
        'spt_version_constraint' => '3.8.0',
    ]);
});

it('serializes every field of a version hydrated by the mod version query builder', function (): void {
    $version = new ModVersionQueryBuilder($this->mod->id)->apply()->findOrFail($this->version->id);

    $data = new ModVersionResource($version)->resolve(request());

    expect($data)->toHaveKeys([
        'id', 'hub_id', 'version', 'description', 'link', 'content_length',
        'spt_version_constraint', 'downloads', 'fika_compatibility',
        'published_at', 'created_at', 'updated_at',
    ]);
});

/**
 * A 1.0.0 version with a 4.x build and a 3.x build, each covering one released SPT version.
 *
 * @return array{version: ModVersion, build4: ModVersionBuild, build3: ModVersionBuild}
 */
function twoBuildVersion(Mod $mod): array
{
    $spt3 = SptVersion::factory()->state(['version' => '3.11.4'])->create();
    $spt4 = SptVersion::factory()->state(['version' => '4.0.1'])->create();

    $version = ModVersion::factory()->create([
        'mod_id' => $mod->id,
        'version' => '1.0.0',
        'spt_version_constraint' => '~4.0.0',
    ]);

    $build4 = $version->builds()->firstOrFail();
    $build4->update(['content_length' => 4000]);
    $build4->sptVersions()->sync([$spt4->id]);

    $build3 = ModVersionBuild::factory()->for($version, 'modVersion')->create([
        'spt_version_constraint' => '~3.11.0',
        'content_length' => 3000,
    ]);
    $build3->sptVersions()->sync([$spt3->id]);

    $version->sptVersions()->sync([$spt3->id, $spt4->id]);

    return ['version' => $version, 'build4' => $build4, 'build3' => $build3];
}

it('adds a builds list without changing existing fields', function (): void {
    $mod = Mod::factory()->create();
    ['version' => $version, 'build4' => $build4, 'build3' => $build3] = twoBuildVersion($mod);

    $loaded = new ModVersionQueryBuilder($mod->id)->apply()->findOrFail($version->id);
    $data = new ModVersionResource($loaded)->resolve(request());

    expect($data['link'])->toBe(route('mod.version.download', [$mod->id, $mod->slug, '1.0.0']))
        ->and($data['content_length'])->toBe($loaded->content_length)
        ->and($data['spt_version_constraint'])->toBe($loaded->spt_version_constraint)
        ->and($data['builds'])->toHaveCount(2)
        ->and(array_keys($data['builds'][0]))->toBe(['id', 'link', 'content_length', 'spt_version_constraint', 'verification_status'])
        ->and($data['builds'][0]['id'])->toBe($build4->id)
        ->and($data['builds'][0]['link'])->toBe(route('mod.version.build.download', [$mod->id, $mod->slug, '1.0.0', $build4->id]))
        ->and($data['builds'][0]['content_length'])->toBe(4000)
        ->and($data['builds'][0]['spt_version_constraint'])->toBe('~4.0.0')
        ->and($data['builds'][1]['id'])->toBe($build3->id);
});

it('points link and content_length at the matching build when filtered by SPT version', function (): void {
    $mod = Mod::factory()->create();
    ['version' => $version, 'build3' => $build3] = twoBuildVersion($mod);

    $loaded = ModVersion::with(['mod', 'visibleBuilds.sptVersions'])->findOrFail($version->id);
    $data = new ModVersionResource($loaded)->resolve(request()->merge(['filter' => ['spt_version' => '3.11.4']]));

    expect($data['link'])->toBe(route('mod.version.build.download', [$mod->id, $mod->slug, '1.0.0', $build3->id]))
        ->and($data['content_length'])->toBe(3000);
});

it('omits disabled and unreleased-only builds from builds', function (): void {
    $mod = Mod::factory()->create();
    ['version' => $version, 'build4' => $build4, 'build3' => $build3] = twoBuildVersion($mod);

    $unreleased = SptVersion::factory()->unpublished()->state(['version' => '4.1.0'])->create();
    $unreleasedOnly = ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => '~4.1.0']);
    $unreleasedOnly->sptVersions()->sync([$unreleased->id]);

    $build3->update(['disabled' => true]);

    $loaded = new ModVersionQueryBuilder($mod->id)->apply()->findOrFail($version->id);
    $data = new ModVersionResource($loaded)->resolve(request());

    expect(array_column($data['builds'], 'id'))->toBe([$build4->id]);
});

it('limits the response to the requested fields plus the required ones and builds', function (): void {
    $version = new ModVersionQueryBuilder($this->mod->id)->withFields(['link'])->apply()->findOrFail($this->version->id);

    $data = new ModVersionResource($version)->resolve(request()->merge(['fields' => 'link']));

    expect(array_keys($data))->toEqualCanonicalizing(['id', 'version', 'link', 'builds']);
});
