<?php

declare(strict_types=1);

use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\Scopes\PublishedSptVersionScope;
use App\Models\SptVersion;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    config()->set('verification.auto_enabled', false);
    $this->withoutDefer();
    $this->freezeSecond();

    SptVersion::factory()->publishedAt(now()->subYear())->create(['version' => '4.0.0']);
    SptVersion::factory()->publishedAt(now()->subMonths(9))->create(['version' => '4.0.13']);
    SptVersion::factory()->publishedAt(now()->subMonths(4))->create(['version' => '4.1.0']);
    SptVersion::factory()->publishedAt(now()->subMonths(3))->create(['version' => '4.1.3']);
    $this->spt5 = SptVersion::factory()->scheduled(now()->addDays(10))->create(['version' => '5.0.0']);
});

function openRangeVersion(string $constraint, ?CarbonInterface $publishedAt): ModVersion
{
    return ModVersion::factory()->for(Mod::factory())->create([
        'spt_version_constraint' => $constraint,
        'published_at' => $publishedAt,
        'created_at' => $publishedAt ?? now(),
    ]);
}

function linkedToSpt(ModVersion $version, string $sptVersion): bool
{
    return DB::table('mod_version_spt_version')
        ->join('spt_versions', 'spt_versions.id', '=', 'mod_version_spt_version.spt_version_id')
        ->where('mod_version_spt_version.mod_version_id', $version->id)
        ->where('spt_versions.version', $sptVersion)
        ->exists();
}

function constraintOf(ModVersion $version): string
{
    return DB::table('mod_version_builds')->where('mod_version_id', $version->id)->sole()->spt_version_constraint;
}

it('rewrites a 4.1 range to its tilde form', function (): void {
    $version = openRangeVersion('>=4.1.3', now()->subMonths(2));
    expect(linkedToSpt($version, '5.0.0'))->toBeTrue();

    $this->artisan('app:rewrite-open-spt-constraints')->assertSuccessful();

    expect(constraintOf($version))->toBe('~4.1.3')
        ->and(DB::table('mod_versions')->where('id', $version->id)->value('spt_version_constraint'))->toBe('~4.1.3')
        ->and(linkedToSpt($version, '4.1.3'))->toBeTrue()
        ->and(linkedToSpt($version, '5.0.0'))->toBeFalse();
});

it('bounds an exclusive range', function (): void {
    $version = openRangeVersion('>4.1.3', now()->subMonths(2));
    expect(linkedToSpt($version, '5.0.0'))->toBeTrue();

    $this->artisan('app:rewrite-open-spt-constraints')->assertSuccessful();

    expect(constraintOf($version))->toBe('>4.1.3 <4.2.0');
});

it('keeps the line the author started from', function (): void {
    $version = openRangeVersion('>=4.0.0', now()->subMonths(6));
    expect(linkedToSpt($version, '5.0.0'))->toBeTrue();

    $this->artisan('app:rewrite-open-spt-constraints')->assertSuccessful();

    expect(constraintOf($version))->toBe('~4.0.0');
});

it('moves an unbounded range to the newest line before 5', function (): void {
    $version = openRangeVersion('*', now()->subMonths(5));
    expect(linkedToSpt($version, '5.0.0'))->toBeTrue();

    $this->artisan('app:rewrite-open-spt-constraints')->assertSuccessful();

    expect(constraintOf($version))->toBe('~4.1.0');
});

it('skips a range that starts before the line current at publish', function (): void {
    $version = openRangeVersion('>=4.0.13', now()->subMonth());

    $this->artisan('app:rewrite-open-spt-constraints')
        ->expectsOutputToContain('Skipped')
        ->expectsOutputToContain('>=4.0.13')
        ->assertSuccessful();

    expect(constraintOf($version))->toBe('>=4.0.13');
});

it('uses created_at for drafts', function (): void {
    $version = openRangeVersion('>=4.0.13', null);

    $this->artisan('app:rewrite-open-spt-constraints')
        ->expectsOutputToContain('Skipped')
        ->assertSuccessful();

    expect(constraintOf($version))->toBe('>=4.0.13');
});

it('skips a version pinned to publish with 5.0.0', function (): void {
    $version = openRangeVersion('>=4.1.3', null);
    DB::table('mod_version_spt_version')
        ->where('mod_version_id', $version->id)
        ->where('spt_version_id', $this->spt5->id)
        ->update(['pinned_to_spt_publish' => true]);

    $this->artisan('app:rewrite-open-spt-constraints')
        ->expectsOutputToContain('publishes with SPT 5.0.0')
        ->assertSuccessful();

    expect(constraintOf($version))->toBe('>=4.1.3')
        ->and(linkedToSpt($version, '5.0.0'))->toBeTrue();
});

it('re-links a rewritten draft', function (): void {
    $version = openRangeVersion('>=4.1.3', null);
    expect(linkedToSpt($version, '5.0.0'))->toBeTrue();

    $this->artisan('app:rewrite-open-spt-constraints')->assertSuccessful();

    expect(constraintOf($version))->toBe('~4.1.3')
        ->and(linkedToSpt($version, '5.0.0'))->toBeFalse();
});

it('leaves constraints that do not accept 5.0.0 or already pass', function (): void {
    $versions = collect(['~5.0.0', '~4.1', '~4.1.3'])
        ->map(fn (string $constraint): ModVersion => openRangeVersion($constraint, now()->subMonths(2)));

    $this->artisan('app:rewrite-open-spt-constraints')->assertSuccessful();

    expect($versions->map(constraintOf(...))->all())->toBe(['~5.0.0', '~4.1', '~4.1.3']);
});

it('rewrites only the open build of a two-build version', function (): void {
    $version = openRangeVersion('~4.1.3', now()->subMonths(6));
    $first = $version->builds()->sole();
    $second = ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => '>=4.0.0']);
    expect(linkedToSpt($version, '5.0.0'))->toBeTrue();

    $this->artisan('app:rewrite-open-spt-constraints')->assertSuccessful();

    expect($second->refresh()->spt_version_constraint)->toBe('~4.0.0')
        ->and($first->refresh()->spt_version_constraint)->toBe('~4.1.3')
        ->and(linkedToSpt($version, '5.0.0'))->toBeFalse();
});

it('changes nothing on a dry run', function (): void {
    $version = openRangeVersion('>=4.1.3', now()->subMonths(2));

    $this->artisan('app:rewrite-open-spt-constraints', ['--dry-run' => true])
        ->expectsOutputToContain('~4.1.3')
        ->expectsOutputToContain('Dry run: nothing was saved.')
        ->assertSuccessful();

    expect(constraintOf($version))->toBe('>=4.1.3')
        ->and(linkedToSpt($version, '5.0.0'))->toBeTrue();
});

it('keeps updated_at', function (): void {
    $version = openRangeVersion('>=4.1.3', now()->subMonths(2));
    $build = $version->builds()->sole();
    $versionUpdatedAt = $version->refresh()->updated_at;
    $buildUpdatedAt = $build->refresh()->updated_at;

    $this->travel(1)->hours();
    $this->artisan('app:rewrite-open-spt-constraints')->assertSuccessful();

    expect($version->refresh()->updated_at->equalTo($versionUpdatedAt))->toBeTrue()
        ->and($build->refresh()->updated_at->equalTo($buildUpdatedAt))->toBeTrue()
        ->and($build->spt_version_constraint)->toBe('~4.1.3');
});

it('updates mod counts', function (): void {
    openRangeVersion('>=4.1.3', now()->subMonths(2));
    openRangeVersion('~5.0.0', now()->subMonths(2));

    $this->artisan('app:rewrite-open-spt-constraints')->assertSuccessful();

    expect(SptVersion::query()->withoutGlobalScope(PublishedSptVersionScope::class)->find($this->spt5->id)->mod_count)->toBe(1);
});

it('does nothing on a second run', function (): void {
    openRangeVersion('>=4.1.3', now()->subMonths(2));

    $this->artisan('app:rewrite-open-spt-constraints')->assertSuccessful();
    $this->artisan('app:rewrite-open-spt-constraints')
        ->expectsOutputToContain('Rewrote 0 builds')
        ->assertSuccessful();
});
