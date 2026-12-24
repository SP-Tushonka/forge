<?php

declare(strict_types=1);

use App\Enums\VerificationStatus;
use App\Enums\VerificationTrigger;
use App\Jobs\RetryHeldVerificationsJob;
use App\Jobs\RunVerificationJob;
use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\SptVersion;
use App\Models\VerificationResult;
use App\Services\Verification\BuildHoldService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Laravel\Scout\Jobs\MakeSearchable;

beforeEach(function (): void {
    $this->withoutDefer();
    config()->set('verification.auto_enabled', true);
    Queue::fake();

    $this->spt = SptVersion::factory()->create(['version' => '4.0.13']);
});

/**
 * The only build of a new version, held on creation while automatic checks are on. Its upload check is removed.
 *
 * @param  array<string, mixed>  $version
 */
function retryableBuild(array $version = []): ModVersionBuild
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

function recordCheck(ModVersionBuild $build, VerificationStatus $status): VerificationResult
{
    return VerificationResult::factory()->forBuild($build)->create([
        'status' => $status,
        'details' => ['checked' => resolve(BuildHoldService::class)->fingerprint($build)],
        'completed_at' => $status === VerificationStatus::Running ? null : now(),
    ]);
}

function runRetryJob(): void
{
    new RetryHeldVerificationsJob()->handle(resolve(BuildHoldService::class));
}

it('checks a held build again after an error', function (): void {
    $build = retryableBuild();
    recordCheck($build, VerificationStatus::Error);
    Queue::fake();

    runRetryJob();

    expect(VerificationResult::query()->where('status', VerificationStatus::Pending)->sole())
        ->trigger->toBe(VerificationTrigger::Retry)
        ->mod_version_build_id->toBe($build->id);
    Queue::assertPushedOn('verification', RunVerificationJob::class);
});

it('checks a held build that never got a check', function (): void {
    $build = retryableBuild();

    runRetryJob();

    expect(VerificationResult::query()->sole())
        ->trigger->toBe(VerificationTrigger::Retry)
        ->mod_version_build_id->toBe($build->id);
});

it('leaves a held build alone after a failed check', function (): void {
    $build = retryableBuild();
    recordCheck($build, VerificationStatus::Failed);

    runRetryJob();

    expect(VerificationResult::query()->count())->toBe(1)
        ->and($build->fresh()->isHeld())->toBeTrue();
});

it('leaves a held build alone while it is being checked', function (): void {
    $build = retryableBuild();
    recordCheck($build, VerificationStatus::Running);

    runRetryJob();

    expect(VerificationResult::query()->sole()->status)->toBe(VerificationStatus::Running);
});

it('releases a held build whose check already passed', function (): void {
    $build = retryableBuild();
    recordCheck($build, VerificationStatus::Passed);

    runRetryJob();

    expect($build->fresh()->isHeld())->toBeFalse()
        ->and($build->modVersion->fresh()->held_at)->toBeNull()
        ->and(VerificationResult::query()->count())->toBe(1);
});

it('includes unpublished versions and addon versions', function (): void {
    $build = retryableBuild(['published_at' => null]);
    $addonVersion = AddonVersion::factory()
        ->for(Addon::factory()->for($build->modVersion->mod)->unpublished())
        ->create(['published_at' => null]);
    VerificationResult::query()->delete();

    runRetryJob();

    $retries = VerificationResult::query()->where('trigger', VerificationTrigger::Retry)->get();

    expect($retries)->toHaveCount(2)
        ->and($retries->firstWhere('mod_version_build_id', $build->id))->not->toBeNull()
        ->and($retries->firstWhere('verifiable_type', AddonVersion::class)?->verifiable_id)->toBe($addonVersion->id);
});

it('skips disabled builds and builds of disabled versions', function (): void {
    retryableBuild()->updateQuietly(['disabled' => true]);
    retryableBuild()->modVersion->updateQuietly(['disabled' => true]);
    $addonVersion = AddonVersion::factory()->disabled()->create();
    VerificationResult::query()->delete();

    runRetryJob();

    expect($addonVersion->isHeld())->toBeTrue()
        ->and(VerificationResult::query()->exists())->toBeFalse();
});

it('carries on with the other builds when one of them fails', function (): void {
    Exceptions::fake();
    $broken = retryableBuild();
    $other = retryableBuild();
    VerificationResult::creating(function (VerificationResult $result) use ($broken): void {
        throw_if($result->mod_version_build_id === $broken->id, RuntimeException::class, 'Broken');
    });

    runRetryJob();

    expect(VerificationResult::query()->sole()->mod_version_build_id)->toBe($other->id);
    Exceptions::assertReported(RuntimeException::class);
});

it('repairs a version marked held while one of its builds is public', function (): void {
    config()->set('verification.auto_enabled', false);
    $version = retryableBuild()->modVersion;
    DB::table('mod_versions')->where('id', $version->id)->update(['held_at' => now()]);
    DB::table('mod_version_spt_version')->where('mod_version_id', $version->id)->delete();
    $isPublic = fn (): bool => ModVersion::query()->whereKey($version->id)->exists();

    expect($isPublic())->toBeFalse();

    config()->set('verification.auto_enabled', true);
    config()->set('scout.queue', true);
    Queue::fake();

    runRetryJob();

    expect($version->fresh()->held_at)->toBeNull()
        ->and($version->sptVersions()->pluck('spt_versions.id')->all())->toBe([$this->spt->id])
        ->and($isPublic())->toBeTrue();
    Queue::assertPushed(
        MakeSearchable::class,
        fn (MakeSearchable $job): bool => $job->models->sole()->is($version->mod),
    );
});

it('holds a version again when none of its enabled builds is available', function (): void {
    $version = retryableBuild()->modVersion;
    DB::table('mod_versions')->where('id', $version->id)->update(['held_at' => null]);
    $isPublic = fn (): bool => ModVersion::query()->whereKey($version->id)->exists();

    expect($isPublic())->toBeTrue();

    runRetryJob();

    expect($version->fresh()->held_at)->not->toBeNull()
        ->and($isPublic())->toBeFalse();
});

it('leaves a version alone when all of its builds are held', function (): void {
    $build = retryableBuild();
    recordCheck($build, VerificationStatus::Failed);
    $version = $build->modVersion->fresh();
    $mod = $version->mod->fresh();

    $this->travel(1)->hours();

    runRetryJob();

    expect($version->held_at)->not->toBeNull()
        ->and($version->fresh())
        ->held_at->toEqual($version->held_at)
        ->updated_at->toEqual($version->updated_at)
        ->and($mod->fresh()->updated_at)->toEqual($mod->updated_at);
});

it('leaves a version without an enabled build alone', function (Closure $remove): void {
    $build = retryableBuild();
    $remove($build);
    DB::table('mod_versions')->where('id', $build->mod_version_id)->update(['held_at' => null]);
    $version = ModVersion::query()->findOrFail($build->mod_version_id);

    $this->travel(1)->hours();

    runRetryJob();

    expect($version->fresh()->updated_at)->toEqual($version->updated_at);
})->with([
    'no builds' => [fn (ModVersionBuild $build): int => DB::table('mod_version_builds')->where('id', $build->id)->delete()],
    'only disabled builds' => [fn (ModVersionBuild $build): int => DB::table('mod_version_builds')->where('id', $build->id)->update(['disabled' => true])],
]);
