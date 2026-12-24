<?php

declare(strict_types=1);

use App\Enums\VerificationStatus;
use App\Enums\VerificationTrigger;
use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\SptVersion;
use App\Models\VerificationResult;
use App\Services\Verification\BuildHoldService;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laravel\Scout\Jobs\MakeSearchable;

beforeEach(function (): void {
    $this->withoutDefer();
    config()->set('verification.auto_enabled', true);
    Queue::fake();

    $this->spt = SptVersion::factory()->create(['version' => '4.0.13']);
    $this->service = resolve(BuildHoldService::class);
});

/**
 * The only build of a new version, held on creation while automatic checks are on. Its upload check is removed, so each
 * test adds the one it needs.
 *
 * @param  array<string, mixed>  $version
 */
function buildOfNewVersion(array $version = []): ModVersionBuild
{
    $build = ModVersion::factory()
        ->for(Mod::factory()->create(['published_at' => now()->subWeek()]))
        ->create([
            'version' => '1.0.0',
            'spt_version_constraint' => '~4.0.0',
            'published_at' => now()->subHour(),
            ...$version,
        ])
        ->builds()
        ->sole();

    VerificationResult::query()->delete();

    return $build;
}

/**
 * A check that recorded what it compared the file with, read back from the database as a job would.
 *
 * @param  array<string, mixed>  $attributes
 */
function checkOf(ModVersionBuild|AddonVersion $target, VerificationStatus $status = VerificationStatus::Running, array $attributes = []): VerificationResult
{
    $factory = $target instanceof ModVersionBuild
        ? VerificationResult::factory()->forBuild($target)
        : VerificationResult::factory()->forAddonVersion($target);

    return $factory->create([
        'status' => $status,
        'details' => ['checked' => resolve(BuildHoldService::class)->fingerprint($target)],
        'completed_at' => $status === VerificationStatus::Running ? null : now(),
        ...$attributes,
    ])->fresh();
}

it('releases a held build when the check that passed still applies', function (): void {
    $this->freezeSecond();
    $build = buildOfNewVersion(['created_at' => now()->subDays(2)]);
    $build->updateQuietly(['created_at' => now()->subHour()]);

    $version = $build->modVersion;
    $isPublic = fn (): bool => ModVersion::query()->whereKey($version->id)->exists();

    expect($version->fresh())
        ->held_at->not->toBeNull()
        ->latest_build_at->toEqual(now()->subDays(2))
        ->and($version->sptVersions()->count())->toBe(0)
        ->and($isPublic())->toBeFalse()
        ->and($version->mod->fresh()->shouldBeSearchable())->toBeFalse();

    config()->set('scout.queue', true);

    expect($this->service->conclude(checkOf($build), VerificationStatus::Passed))->toBeTrue()
        ->and($build->fresh())
        ->held_at->toBeNull()
        ->verification_status->toBe(VerificationStatus::Passed)
        ->last_verified_at->toEqual(now())
        ->and($version->fresh())
        ->held_at->toBeNull()
        ->verification_status->toBe(VerificationStatus::Passed)
        ->latest_build_at->toEqual(now()->subHour())
        ->and($version->sptVersions()->pluck('spt_versions.id')->all())->toBe([$this->spt->id])
        ->and($isPublic())->toBeTrue();

    Queue::assertPushed(MakeSearchable::class, 1);
    Queue::assertPushed(
        MakeSearchable::class,
        fn (MakeSearchable $job): bool => $job->models->sole()->is($version->mod)
            && $job->models->sole()->toSearchableArray()['latestVersion'] === $this->spt->version_formatted,
    );
});

it('ignores a passed check for older details', function (Closure $change): void {
    $build = buildOfNewVersion();
    $result = checkOf($build);

    $change($build->fresh());

    expect($this->service->conclude($result, VerificationStatus::Passed))->toBeFalse()
        ->and($build->fresh())
        ->held_at->not->toBeNull()
        ->verification_status->toBeNull()
        ->and($build->modVersion->fresh()->held_at)->not->toBeNull();
})->with([
    'link' => [fn (ModVersionBuild $build): bool => $build->update(['link' => 'https://example.com/v2.7z'])],
    'version number' => [fn (ModVersionBuild $build): bool => $build->modVersion->update(['version' => '1.0.1'])],
    'GUID' => [fn (ModVersionBuild $build): bool => $build->modVersion->mod->update(['guid' => 'com.example.renamed'])],
    'range' => [fn (ModVersionBuild $build): bool => $build->update(['spt_version_constraint' => '~4.1.0'])],
    'VirusTotal links' => [fn (ModVersionBuild $build): int => $build->virusTotalLinks()->update(['url' => 'https://www.virustotal.com/gui/file/'.str_repeat('a', 64)])],
]);

it('ignores a check that never recorded what it checked', function (): void {
    $build = buildOfNewVersion();

    expect($this->service->conclude(checkOf($build, attributes: ['details' => null]), VerificationStatus::Passed))->toBeFalse()
        ->and($build->fresh()->isHeld())->toBeTrue();
});

it('keeps a failed build held', function (): void {
    $build = buildOfNewVersion();

    expect($this->service->conclude(checkOf($build), VerificationStatus::Failed))->toBeTrue()
        ->and($build->fresh())
        ->held_at->not->toBeNull()
        ->verification_status->toBe(VerificationStatus::Failed)
        ->and($build->modVersion->fresh()->held_at)->not->toBeNull();
});

it('publishes a scheduled version on its date, not when it passes', function (): void {
    $build = buildOfNewVersion(['published_at' => now()->addWeek()]);
    $public = ModVersion::query()->whereKey($build->mod_version_id);

    $this->service->conclude(checkOf($build), VerificationStatus::Passed);

    expect($build->fresh()->isHeld())->toBeFalse()
        ->and($build->modVersion->fresh()->held_at)->toBeNull()
        ->and($public->clone()->exists())->toBeFalse();

    $this->travel(8)->days();

    expect($public->clone()->publiclyVisible()->exists())->toBeTrue();
});

it('shows a version whose date passed while it was held once it is released', function (): void {
    $build = buildOfNewVersion(['published_at' => now()->addDay()]);
    $public = ModVersion::query()->whereKey($build->mod_version_id);

    $this->travel(2)->days();

    expect($public->clone()->exists())->toBeFalse();

    $this->service->conclude(checkOf($build), VerificationStatus::Passed);

    expect($public->clone()->publiclyVisible()->exists())->toBeTrue();
});

it('releases an addon version of an unpublished addon without losing its compatibility', function (): void {
    $modVersion = buildOfNewVersion()->modVersion;
    $addon = Addon::factory()->for($modVersion->mod)->unpublished()->create();
    $addonVersion = AddonVersion::factory()->for($addon)->create(['mod_version_constraint' => '^1.0.0']);
    $compatible = fn (): array => DB::table('addon_resolved_mod_versions')
        ->where('addon_version_id', $addonVersion->id)
        ->pluck('mod_version_id')
        ->all();

    expect($compatible())->toBe([$modVersion->id]);

    $this->service->conclude(checkOf($addonVersion), VerificationStatus::Passed);

    expect($addonVersion->fresh())
        ->held_at->toBeNull()
        ->verification_status->toBe(VerificationStatus::Passed)
        ->and($compatible())->toBe([$modVersion->id]);
});

it('hides a live build when it is held', function (): void {
    config()->set('verification.auto_enabled', false);
    $build = buildOfNewVersion();
    $build->updateQuietly(['verification_status' => VerificationStatus::Passed, 'last_verified_at' => now()]);

    expect($build->modVersion->fresh()->held_at)->toBeNull();

    $this->service->hold($build);

    expect($build->fresh())
        ->held_at->not->toBeNull()
        ->verification_status->toBeNull()
        ->last_verified_at->toBeNull()
        ->and($build->modVersion->fresh()->held_at)->not->toBeNull()
        ->and($build->modVersion->sptVersions()->count())->toBe(0)
        ->and($build->modVersion->mod->fresh()->shouldBeSearchable())->toBeFalse();
});

it('does not hold a build below the minimum SPT version', function (): void {
    $build = buildOfNewVersion(['spt_version_constraint' => '~3.11.0']);

    $this->service->hold($build);

    expect($build->fresh()->isHeld())->toBeFalse();
});

it('checks the current file after a result that no longer applies', function (): void {
    $build = buildOfNewVersion();
    $result = checkOf($build, VerificationStatus::Failed, ['download_url' => 'https://example.com/old.7z']);

    $this->service->recheck($result);

    expect(VerificationResult::query()->where('status', VerificationStatus::Pending)->sole())
        ->mod_version_build_id->toBe($build->id)
        ->trigger->toBe(VerificationTrigger::DetailsUpdated)
        ->download_url->toBe($build->link);
});

it('checks a link that changed while the result of the old one was being saved', function (): void {
    $build = buildOfNewVersion();
    $result = checkOf($build);

    $this->service->conclude($result, VerificationStatus::Passed);
    $build->fresh()->update(['link' => 'https://example.com/v2.7z']);
    $result->update(['status' => VerificationStatus::Passed]);

    $this->service->recheck($result);

    expect($build->fresh()->isHeld())->toBeTrue()
        ->and(VerificationResult::query()->where('status', VerificationStatus::Pending)->sole()->download_url)
        ->toBe('https://example.com/v2.7z');
});

it('queues no other check after a result that still applies or never recorded what it checked', function (array $attributes): void {
    $build = buildOfNewVersion();

    $this->service->recheck(checkOf($build, VerificationStatus::Error, $attributes));

    expect(VerificationResult::query()->where('status', VerificationStatus::Pending)->exists())->toBeFalse();
})->with([
    'still applies' => [[]],
    'recorded nothing' => [['details' => null, 'download_url' => 'https://example.com/old.7z']],
]);

it('settles a held build from its latest check', function (VerificationStatus $status, bool $held, int $retries): void {
    $build = buildOfNewVersion();
    checkOf($build, $status);

    $this->service->settleHeld($build);

    expect($build->fresh()->isHeld())->toBe($held)
        ->and(VerificationResult::query()->where('trigger', VerificationTrigger::Retry)->count())->toBe($retries);
})->with([
    'passed: released' => [VerificationStatus::Passed, false, 0],
    'failed: waits' => [VerificationStatus::Failed, true, 0],
    'errored: checked again' => [VerificationStatus::Error, true, 1],
]);

it('checks a held build again when its last check no longer counts', function (array $attributes): void {
    $build = buildOfNewVersion();
    checkOf($build, VerificationStatus::Passed, $attributes);

    $this->service->settleHeld($build);

    expect($build->fresh()->isHeld())->toBeTrue()
        ->and(VerificationResult::query()->where('trigger', VerificationTrigger::Retry)->count())->toBe(1);
})->with([
    'finished before the hold began' => [['completed_at' => '2020-01-01 00:00:00']],
    'was for another link' => [['download_url' => 'https://example.com/old.7z']],
]);

it('checks a held build that never got a check', function (): void {
    $build = buildOfNewVersion();

    $this->service->settleHeld($build);

    expect($build->fresh()->isHeld())->toBeTrue()
        ->and(VerificationResult::query()->sole()->trigger)->toBe(VerificationTrigger::Retry);
});

it('records the passed status when it settles a held build', function (): void {
    $build = buildOfNewVersion();
    checkOf($build, VerificationStatus::Passed);

    $this->service->settleHeld($build);

    expect($build->fresh()->verification_status)->toBe(VerificationStatus::Passed)
        ->and($build->modVersion->fresh()->verification_status)->toBe(VerificationStatus::Passed);
});

it('releases nothing when the link changed after the build was loaded', function (Closure $attempt): void {
    $build = buildOfNewVersion();
    $result = checkOf($build, VerificationStatus::Passed)->setRelation('build', $build);
    $build->fresh()->update(['link' => 'https://example.com/v2.7z']);

    $attempt($this->service, $build, $result);

    expect($build->fresh())
        ->link->toBe('https://example.com/v2.7z')
        ->held_at->not->toBeNull()
        ->verification_status->toBeNull();
})->with([
    'conclude' => [function (BuildHoldService $service, ModVersionBuild $build, VerificationResult $result): void {
        $service->conclude($result, VerificationStatus::Passed);
    }],
    'settleHeld' => [function (BuildHoldService $service, ModVersionBuild $build): void {
        $service->settleHeld($build);
    }],
]);

it('ignores a pass when the link changes just before the build is locked', function (): void {
    $build = buildOfNewVersion();
    $result = checkOf($build);

    Event::listen(TransactionBeginning::class, function () use ($build): void {
        DB::table('mod_version_builds')->where('id', $build->id)->update(['link' => 'https://example.com/v2.7z']);
    });

    expect($this->service->conclude($result, VerificationStatus::Passed))->toBeFalse()
        ->and($build->fresh())
        ->link->toBe('https://example.com/v2.7z')
        ->held_at->not->toBeNull()
        ->verification_status->toBeNull();
});

it('keeps a build held when its release breaks halfway, and releases it on the next try', function (): void {
    $build = buildOfNewVersion();
    $version = $build->modVersion;
    checkOf($build, VerificationStatus::Passed);
    config()->set('scout.queue', true);

    $broken = true;
    ModVersion::saved(function () use (&$broken): void {
        throw_if($broken, RuntimeException::class, 'Interrupted');
    });

    expect(fn () => $this->service->settleHeld($build))->toThrow(RuntimeException::class, 'Interrupted')
        ->and($build->fresh())
        ->held_at->not->toBeNull()
        ->verification_status->toBeNull()
        ->and($version->fresh()->held_at)->not->toBeNull()
        ->and($version->sptVersions()->count())->toBe(0);

    Queue::assertNotPushed(MakeSearchable::class);

    $broken = false;
    $this->service->settleHeld($build);

    expect($build->fresh()->isHeld())->toBeFalse()
        ->and($version->fresh()->held_at)->toBeNull()
        ->and($version->sptVersions()->count())->toBe(1);

    Queue::assertPushed(MakeSearchable::class, 1);
});

it('leaves the version alone when the build was deleted during its check', function (): void {
    $build = buildOfNewVersion();
    $result = checkOf($build);

    $build->fresh()->delete();

    $this->assertModelMissing($result);
    expect($this->service->conclude($result, VerificationStatus::Passed))->toBeFalse()
        ->and($build->modVersion->fresh()->verification_status)->toBeNull();
});
