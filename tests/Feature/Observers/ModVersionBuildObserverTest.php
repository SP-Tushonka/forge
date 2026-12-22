<?php

declare(strict_types=1);

use App\Enums\VerificationStatus;
use App\Enums\VerificationTrigger;
use App\Jobs\RunVerificationJob;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\User;
use App\Models\VerificationResult;
use App\Models\VirusTotalLink;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    config()->set('verification.auto_enabled', false);

    $this->mod = Mod::factory()->for(User::factory(), 'owner')->create();
});

it('queues verification for a new build, not for a new version', function (): void {
    config()->set('verification.auto_enabled', true);
    Queue::fake();

    $version = ModVersion::factory()->for($this->mod)->create(['spt_version_constraint' => '~4.0.0']);
    $first = $version->builds()->sole();
    $second = ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => '~4.1.0']);

    $results = VerificationResult::query()->orderBy('id')->get();

    expect($results->pluck('mod_version_build_id')->all())->toBe([$first->id, $second->id])
        ->and($results->pluck('download_url')->all())->toBe([$first->link, $second->link])
        ->and($results->pluck('trigger')->all())->toBe([VerificationTrigger::Upload, VerificationTrigger::Upload])
        ->and($results->pluck('verifiable_type')->all())->toBe([ModVersion::class, ModVersion::class])
        ->and($results->pluck('verifiable_id')->all())->toBe([$version->id, $version->id]);

    Queue::assertPushed(RunVerificationJob::class, 2);
});

it('does not queue verification for a new build that cannot be verified', function (array $build, array $version, bool $autoEnabled): void {
    $modVersion = ModVersion::factory()->for($this->mod)->create(['spt_version_constraint' => '~4.0.0', ...$version]);

    config()->set('verification.auto_enabled', $autoEnabled);
    Queue::fake();

    ModVersionBuild::factory()->for($modVersion, 'modVersion')->create(['spt_version_constraint' => '~4.1.0', ...$build]);

    Queue::assertNotPushed(RunVerificationJob::class);
    expect(VerificationResult::query()->count())->toBe(0);
})->with([
    'automatic verification is off' => [[], [], false],
    'the build has no download link' => [['link' => ''], [], true],
    'the build is disabled' => [['disabled' => true], [], true],
    'the version is disabled' => [[], ['disabled' => true], true],
    'the range is below the minimum SPT version' => [['spt_version_constraint' => '~3.9.0'], [], true],
]);

it('re-verifies only the build whose link changed', function (): void {
    $version = ModVersion::factory()->for($this->mod)->create(['spt_version_constraint' => '~4.0.0']);
    $first = $version->builds()->sole();
    $second = ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => '~4.1.0']);
    $first->updateQuietly(['verification_status' => VerificationStatus::Passed, 'last_verified_at' => now()]);
    $second->updateQuietly(['verification_status' => VerificationStatus::Passed, 'last_verified_at' => now()]);

    config()->set('verification.auto_enabled', true);
    Queue::fake();

    $second->update(['link' => 'https://example.com/spt41-v2.7z']);

    expect($second->refresh())
        ->verification_status->toBeNull()
        ->last_verified_at->toBeNull()
        ->and($first->refresh())
        ->verification_status->toBe(VerificationStatus::Passed);

    $result = VerificationResult::query()->sole();

    expect($result)
        ->mod_version_build_id->toBe($second->id)
        ->trigger->toBe(VerificationTrigger::LinkUpdated)
        ->download_url->toBe('https://example.com/spt41-v2.7z');

    Queue::assertPushed(RunVerificationJob::class, 1);
});

it('clears the status of a build whose link changed without queueing when automatic verification is off', function (): void {
    $version = ModVersion::factory()->for($this->mod)->create(['spt_version_constraint' => '~4.0.0']);
    $build = $version->builds()->sole();
    $build->updateQuietly(['verification_status' => VerificationStatus::Passed, 'last_verified_at' => now()]);
    Queue::fake();

    $build->update(['link' => 'https://example.com/v2.7z']);

    expect($build->refresh())->verification_status->toBeNull()
        ->and($version->refresh())->link->toBe('https://example.com/v2.7z');

    Queue::assertNotPushed(RunVerificationJob::class);
});

it('takes a removed build downloads off the version and mod totals', function (): void {
    $version = ModVersion::factory()->for($this->mod)->create(['spt_version_constraint' => '~4.0.0', 'downloads' => 15]);
    $first = $version->builds()->sole();
    $first->updateQuietly(['downloads' => 10]);

    $second = ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => '~4.1.0', 'downloads' => 5]);
    $second->virusTotalLinks()->create(['url' => 'https://www.virustotal.com/gui/file/abc', 'label' => '']);

    expect((int) DB::table('mods')->where('id', $this->mod->id)->value('downloads'))->toBe(15);

    // A download counted elsewhere after $second was loaded.
    DB::table('mod_version_builds')->where('id', $second->id)->increment('downloads');
    DB::table('mod_versions')->where('id', $version->id)->increment('downloads');

    $second->delete();

    expect((int) DB::table('mod_versions')->where('id', $version->id)->value('downloads'))->toBe(10)
        ->and((int) DB::table('mods')->where('id', $this->mod->id)->value('downloads'))->toBe(10)
        ->and(VirusTotalLink::query()->where('linkable_type', ModVersionBuild::class)->where('linkable_id', $second->id)->exists())->toBeFalse()
        ->and($version->builds()->pluck('id')->all())->toBe([$first->id]);
});
