<?php

declare(strict_types=1);

use App\Models\AddonVersion;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Support\ModVersionBuildBackfill;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

function runModVersionBuildBackfill(): void
{
    (require database_path('migrations/2026_12_09_000002_backfill_mod_version_builds.php'))->up();
    (require database_path('migrations/2026_12_09_000003_backfill_build_stats_and_dates.php'))->up();
}

function insertBuildsBackfillSptVersion(string $version, ?string $publishDate): int
{
    [$major, $minor, $patch] = array_map(intval(...), explode('.', $version));

    return DB::table('spt_versions')->insertGetId([
        'version' => $version,
        'version_major' => $major,
        'version_minor' => $minor,
        'version_patch' => $patch,
        'link' => 'https://example.com/spt',
        'color_class' => 'green',
        'publish_date' => $publishDate,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function insertBuildsBackfillVersion(int $modId, array $attributes = []): int
{
    return DB::table('mod_versions')->insertGetId([
        'mod_id' => $modId,
        'version' => '1.0.0',
        'version_major' => 1,
        'description' => 'Notes',
        'link' => 'https://example.com/mod.7z',
        'published_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
        ...$attributes,
    ]);
}

/**
 * @param  list<int>  $sptVersionIds
 */
function attachBuildsBackfillSptVersions(int $versionId, array $sptVersionIds): void
{
    DB::table('mod_version_spt_version')->insert(array_map(fn (int $sptVersionId): array => [
        'mod_version_id' => $versionId,
        'spt_version_id' => $sptVersionId,
        'pinned_to_spt_publish' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ], $sptVersionIds));
}

function buildsBackfillBuildId(int $versionId): int
{
    return (int) DB::table('mod_version_builds')->where('mod_version_id', $versionId)->value('id');
}

/**
 * @return array<string, int>
 */
function buildsBackfillCounts(): array
{
    return [
        'builds' => DB::table('mod_version_builds')->count(),
        'build_spt_versions' => DB::table('mod_version_build_spt_version')->count(),
        'virus_total_links' => DB::table('virus_total_links')->count(),
        'results_with_build' => DB::table('verification_results')->whereNotNull('mod_version_build_id')->count(),
        'spt_line_downloads' => DB::table('mod_spt_line_daily_downloads')->count(),
    ];
}

it('creates one build per version copying link, size, fingerprint, range, verification and downloads', function (): void {
    $modId = Mod::factory()->create()->id;
    $full = insertBuildsBackfillVersion($modId, [
        'content_length' => 123_456,
        'etag' => '"abc123"',
        'last_modified_header' => 'Tue, 01 Dec 2026 10:00:00 GMT',
        'spt_version_constraint' => '~4.1.0',
        'verification_status' => 'passed',
        'last_verified_at' => now()->subDay(),
        'downloads' => 42,
        'created_at' => now()->subMonth(),
    ]);
    $legacy = insertBuildsBackfillVersion($modId, ['version' => '0.9.0', 'spt_version_constraint' => '']);

    runModVersionBuildBackfill();

    foreach ([$full, $legacy] as $versionId) {
        $version = (array) DB::table('mod_versions')->find($versionId);
        $builds = DB::table('mod_version_builds')->where('mod_version_id', $versionId)->get();

        expect($builds)->toHaveCount(1);

        $build = (array) $builds->first();

        expect($build)->toMatchArray(Arr::only($version, [
            'link', 'content_length', 'etag', 'last_modified_header', 'spt_version_constraint', 'verification_status',
            'last_verified_at', 'downloads', 'created_at',
        ]))
            ->and($build['disabled'])->toBeFalsy()
            ->and($build['subscribers_notified_at'])->not->toBeNull()
            ->and($build['discord_notification_sent'])->toBeTruthy();
    }
});

it('copies version SPT pivot rows to the build pivot', function (): void {
    $spt410 = insertBuildsBackfillSptVersion('4.1.0', now()->subMonth()->toDateTimeString());
    $spt411 = insertBuildsBackfillSptVersion('4.1.1', now()->subDay()->toDateTimeString());
    $versionId = insertBuildsBackfillVersion(Mod::factory()->create()->id, ['spt_version_constraint' => '~4.1.0']);
    attachBuildsBackfillSptVersions($versionId, [$spt410, $spt411]);

    runModVersionBuildBackfill();

    expect(DB::table('mod_version_build_spt_version')
        ->where('mod_version_build_id', buildsBackfillBuildId($versionId))
        ->pluck('spt_version_id')
        ->map(fn (int|string $id): int => (int) $id)
        ->all())->toEqualCanonicalizing([$spt410, $spt411]);
});

it('copies VirusTotal links to the build and keeps the version rows', function (): void {
    $versionId = insertBuildsBackfillVersion(Mod::factory()->create()->id);
    DB::table('virus_total_links')->insert([
        ['linkable_type' => ModVersion::class, 'linkable_id' => $versionId, 'url' => 'https://www.virustotal.com/gui/file/a', 'label' => 'Client', 'created_at' => now(), 'updated_at' => now()],
        ['linkable_type' => ModVersion::class, 'linkable_id' => $versionId, 'url' => 'https://www.virustotal.com/gui/file/b', 'label' => '', 'created_at' => now(), 'updated_at' => now()],
    ]);

    runModVersionBuildBackfill();

    $buildLinks = DB::table('virus_total_links')
        ->where('linkable_type', ModVersionBuild::class)
        ->where('linkable_id', buildsBackfillBuildId($versionId))
        ->get(['url', 'label'])
        ->map(fn (object $link): array => (array) $link)
        ->all();

    expect($buildLinks)->toEqualCanonicalizing([
        ['url' => 'https://www.virustotal.com/gui/file/a', 'label' => 'Client'],
        ['url' => 'https://www.virustotal.com/gui/file/b', 'label' => ''],
    ])
        ->and(DB::table('virus_total_links')
            ->where('linkable_type', ModVersion::class)
            ->where('linkable_id', $versionId)
            ->count())->toBe(2);
});

it('points verification results at their version build without touching the morph', function (): void {
    $versionId = insertBuildsBackfillVersion(Mod::factory()->create()->id);
    $result = [
        'verifiable_id' => $versionId,
        'status' => 'passed',
        'trigger' => 'manual',
        'download_url' => 'https://example.com/mod.7z',
        'created_at' => now(),
        'updated_at' => now(),
    ];
    $versionResultId = DB::table('verification_results')->insertGetId([...$result, 'verifiable_type' => ModVersion::class]);
    $addonResultId = DB::table('verification_results')->insertGetId([...$result, 'verifiable_type' => AddonVersion::class]);

    runModVersionBuildBackfill();

    $versionResult = DB::table('verification_results')->find($versionResultId);

    expect((int) $versionResult->mod_version_build_id)->toBe(buildsBackfillBuildId($versionId))
        ->and($versionResult->verifiable_type)->toBe(ModVersion::class)
        ->and((int) $versionResult->verifiable_id)->toBe($versionId)
        ->and(DB::table('verification_results')->find($addonResultId)->mod_version_build_id)->toBeNull();
});

it('attaches build-less verification results to the oldest enabled build', function (): void {
    $versionId = insertBuildsBackfillVersion(Mod::factory()->create()->id);
    DB::table('mod_version_builds')->insert([
        'mod_version_id' => $versionId, 'disabled' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $enabledBuildId = DB::table('mod_version_builds')->insertGetId([
        'mod_version_id' => $versionId, 'disabled' => false, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $resultId = DB::table('verification_results')->insertGetId([
        'verifiable_type' => ModVersion::class, 'verifiable_id' => $versionId, 'status' => 'passed', 'trigger' => 'manual',
        'download_url' => 'https://example.com/mod.7z', 'created_at' => now(), 'updated_at' => now(),
    ]);

    ModVersionBuildBackfill::run();

    expect((int) DB::table('verification_results')->find($resultId)->mod_version_build_id)->toBe($enabledBuildId);
});

it('is idempotent', function (): void {
    $sptVersionId = insertBuildsBackfillSptVersion('4.1.0', now()->subMonth()->toDateTimeString());
    $modId = Mod::factory()->create()->id;
    $versionId = insertBuildsBackfillVersion($modId, ['spt_version_constraint' => '~4.1.0']);
    insertBuildsBackfillVersion($modId, ['version' => '0.9.0', 'spt_version_constraint' => '']);
    attachBuildsBackfillSptVersions($versionId, [$sptVersionId]);
    DB::table('virus_total_links')->insert([
        'linkable_type' => ModVersion::class, 'linkable_id' => $versionId, 'url' => 'https://www.virustotal.com/gui/file/a',
        'label' => '', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('verification_results')->insert([
        'verifiable_type' => ModVersion::class, 'verifiable_id' => $versionId, 'status' => 'passed', 'trigger' => 'manual',
        'download_url' => 'https://example.com/mod.7z', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('mod_version_daily_downloads')->insert([
        'mod_version_id' => $versionId, 'mod_id' => $modId, 'date' => '2026-12-01', 'downloads' => 5,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(ModVersionBuildBackfill::run())->toBe(2);

    runModVersionBuildBackfill();
    $counts = buildsBackfillCounts();
    runModVersionBuildBackfill();

    expect(buildsBackfillCounts())->toBe($counts)
        ->and($counts)->toBe([
            'builds' => 2,
            'build_spt_versions' => 1,
            'virus_total_links' => 2,
            'results_with_build' => 1,
            'spt_line_downloads' => 1,
        ])
        ->and(ModVersionBuildBackfill::run())->toBe(0);
});

it('backfills SPT line daily downloads from per-version daily downloads', function (): void {
    $spt3114 = insertBuildsBackfillSptVersion('3.11.4', now()->subYear()->toDateTimeString());
    $spt410 = insertBuildsBackfillSptVersion('4.1.0', now()->subMonth()->toDateTimeString());
    $spt500 = insertBuildsBackfillSptVersion('5.0.0', null);
    $modId = Mod::factory()->create()->id;
    $otherModId = Mod::factory()->create()->id;

    $versionA = insertBuildsBackfillVersion($modId, ['spt_version_constraint' => '>=3.11.4']);
    attachBuildsBackfillSptVersions($versionA, [$spt3114, $spt410, $spt500]);
    $versionA2 = insertBuildsBackfillVersion($modId, ['version' => '1.0.1', 'spt_version_constraint' => '~4.1.0']);
    attachBuildsBackfillSptVersions($versionA2, [$spt410]);
    $versionB = insertBuildsBackfillVersion($modId, ['version' => '0.9.0', 'spt_version_constraint' => '']);
    $unreleasedOnly = insertBuildsBackfillVersion($otherModId, ['spt_version_constraint' => '~5.0.0']);
    attachBuildsBackfillSptVersions($unreleasedOnly, [$spt500]);

    DB::table('mod_version_daily_downloads')->insert(array_map(fn (array $row): array => [
        'mod_version_id' => $row[0],
        'mod_id' => $row[1],
        'date' => $row[2],
        'downloads' => $row[3],
        'created_at' => now(),
        'updated_at' => now(),
    ], [
        [$versionA, $modId, '2026-12-01', 10],
        [$versionA2, $modId, '2026-12-01', 5],
        [$versionB, $modId, '2026-12-01', 3],
        [$versionA, $modId, '2026-12-02', 7],
        [$unreleasedOnly, $otherModId, '2026-12-01', 4],
    ]));

    runModVersionBuildBackfill();

    $rows = DB::table('mod_spt_line_daily_downloads')
        ->get(['mod_id', 'date', 'spt_line', 'downloads'])
        ->map(fn (object $row): array => [(int) $row->mod_id, $row->date, (int) $row->spt_line, (int) $row->downloads])
        ->all();

    expect($rows)->toEqualCanonicalizing([
        [$modId, '2026-12-01', 4, 15],
        [$modId, '2026-12-01', 0, 3],
        [$modId, '2026-12-02', 4, 7],
        [$otherModId, '2026-12-01', 5, 4],
    ]);
});

it('sets latest_build_at to created_at', function (): void {
    $modId = Mod::factory()->create()->id;
    $versionId = insertBuildsBackfillVersion($modId, ['created_at' => '2026-01-02 03:04:05']);
    $alreadySet = insertBuildsBackfillVersion($modId, [
        'version' => '1.0.1',
        'created_at' => '2026-01-02 03:04:05',
        'latest_build_at' => '2026-06-07 08:09:10',
    ]);

    runModVersionBuildBackfill();

    $version = DB::table('mod_versions')->find($versionId);

    expect($version->latest_build_at)->toBe($version->created_at)
        ->and(DB::table('mod_versions')->find($alreadySet)->latest_build_at)->toBe('2026-06-07 08:09:10');
});
