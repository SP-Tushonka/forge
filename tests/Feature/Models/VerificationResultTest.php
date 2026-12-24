<?php

declare(strict_types=1);

use App\Enums\VerificationCheckStatus;
use App\Enums\VerificationCheckType;
use App\Enums\VerificationStatus;
use App\Enums\VerificationTrigger;
use App\Jobs\RunVerificationJob;
use App\Models\AddonVersion;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\User;
use App\Models\VerificationResult;
use Illuminate\Support\Facades\Queue;

it('creates a verification result with factory defaults', function (): void {
    $result = VerificationResult::factory()->create();

    expect($result)
        ->status->toBe(VerificationStatus::Pending)
        ->trigger->toBe(VerificationTrigger::Manual)
        ->download_url->not->toBeEmpty();
});

it('creates a passed verification result', function (): void {
    $result = VerificationResult::factory()->passed()->create();

    expect($result)
        ->status->toBe(VerificationStatus::Passed)
        ->download_ok->toBeTrue()
        ->archive_ok->toBeTrue()
        ->file_tree->toBeArray()
        ->started_at->not->toBeNull()
        ->completed_at->not->toBeNull();
});

it('creates a failed verification result', function (): void {
    $result = VerificationResult::factory()->failed('Test failure')->create();

    expect($result)
        ->status->toBe(VerificationStatus::Failed)
        ->download_ok->toBeFalse()
        ->failure_reason->toBe('Test failure');
});

it('belongs to a build and its mod version', function (): void {
    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create();
    $build = $modVersion->builds()->first();

    $result = VerificationResult::factory()->forBuild($build)->create();

    expect($result->verifiable)
        ->toBeInstanceOf(ModVersion::class)
        ->id->toBe($modVersion->id)
        ->and($result->build->id)->toBe($build->id);
});

it('can be accessed from mod version via verification results relationship', function (): void {
    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create();

    VerificationResult::factory()->forBuild($modVersion->builds()->first())->passed()->create();
    VerificationResult::factory()->forBuild($modVersion->builds()->first())->failed()->create();

    expect($modVersion->verificationResults)->toHaveCount(2)
        ->and($modVersion->latestVerificationResult)->not->toBeNull();
});

it('casts status and trigger to enums', function (): void {
    $result = VerificationResult::factory()->create([
        'status' => VerificationStatus::Running,
        'trigger' => VerificationTrigger::ChangeDetected,
    ]);

    $result->refresh();

    expect($result->status)->toBe(VerificationStatus::Running)
        ->and($result->trigger)->toBe(VerificationTrigger::ChangeDetected);
});

it('creates a pending result and dispatches the verification job', function (): void {
    Queue::fake();

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['spt_version_constraint' => '>=4.0.0']);
    $build = $modVersion->builds()->first();

    $result = VerificationResult::dispatchFor($build, VerificationTrigger::Manual);

    expect($result)->toBeInstanceOf(VerificationResult::class)
        ->status->toBe(VerificationStatus::Pending)
        ->verifiable_type->toBe(ModVersion::class)
        ->verifiable_id->toBe($modVersion->id)
        ->mod_version_build_id->toBe($build->id)
        ->download_url->toBe($build->link);

    Queue::assertPushed(RunVerificationJob::class, 1);
});
it('marks the dispatched job to run only after the database transaction commits', function (): void {
    Queue::fake();

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['spt_version_constraint' => '>=4.0.0']);

    VerificationResult::dispatchFor($modVersion->builds()->first(), VerificationTrigger::Manual);

    Queue::assertPushed(RunVerificationJob::class, fn (RunVerificationJob $job): bool => $job->afterCommit === true);
});

it('does not dispatch when a fresh pending verification exists', function (): void {
    Queue::fake();

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['spt_version_constraint' => '>=4.0.0']);

    VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    $result = VerificationResult::dispatchFor($modVersion->builds()->first(), VerificationTrigger::Manual);

    expect($result)->toBeNull();
    Queue::assertNotPushed(RunVerificationJob::class);
});

it('does not dispatch when a fresh running verification exists', function (): void {
    Queue::fake();

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['spt_version_constraint' => '>=4.0.0']);

    VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Running,
        'created_at' => now()->subMinutes(30),
        'updated_at' => now()->subMinutes(30),
    ]);

    $result = VerificationResult::dispatchFor($modVersion->builds()->first(), VerificationTrigger::Manual);

    expect($result)->toBeNull();
    Queue::assertNotPushed(RunVerificationJob::class);
});

it('dispatches when the existing pending verification is stale', function (): void {
    Queue::fake();

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['spt_version_constraint' => '>=4.0.0']);

    VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
        'created_at' => now()->subHours(25),
        'updated_at' => now()->subHours(25),
    ]);

    $result = VerificationResult::dispatchFor($modVersion->builds()->first(), VerificationTrigger::Manual);

    expect($result)->toBeInstanceOf(VerificationResult::class);
    Queue::assertPushed(RunVerificationJob::class, 1);
});

it('dispatches when the existing running verification is stale', function (): void {
    Queue::fake();

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['spt_version_constraint' => '>=4.0.0']);

    VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Running,
        'created_at' => now()->subMinutes(120),
        'updated_at' => now()->subMinutes(120),
    ]);

    $result = VerificationResult::dispatchFor($modVersion->builds()->first(), VerificationTrigger::Manual);

    expect($result)->toBeInstanceOf(VerificationResult::class);
    Queue::assertPushed(RunVerificationJob::class, 1);
});

it('dispatches when only completed verifications exist', function (): void {
    Queue::fake();

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['spt_version_constraint' => '>=4.0.0']);

    VerificationResult::factory()->forBuild($modVersion->builds()->first())->passed()->create();
    VerificationResult::factory()->forBuild($modVersion->builds()->first())->failed()->create();

    $result = VerificationResult::dispatchFor($modVersion->builds()->first(), VerificationTrigger::Manual);

    expect($result)->toBeInstanceOf(VerificationResult::class);
    Queue::assertPushed(RunVerificationJob::class, 1);
});

it('replaces a waiting background check with a newer one', function (): void {
    Queue::fake();
    $build = ModVersionBuild::factory()->create();
    $waiting = VerificationResult::factory()->forBuild($build)->create(['trigger' => VerificationTrigger::ChecksUpdated]);
    $otherBuild = VerificationResult::factory()
        ->forBuild(ModVersionBuild::factory()->create())
        ->create(['trigger' => VerificationTrigger::ChecksUpdated]);

    $result = VerificationResult::dispatchFor($build, VerificationTrigger::Manual);

    $this->assertModelMissing($waiting);
    $this->assertModelExists($otherBuild);
    expect($result)->toBeInstanceOf(VerificationResult::class);
    Queue::assertPushedOn('verification', RunVerificationJob::class);
});

it('replaces a waiting check for an old link', function (): void {
    Queue::fake();
    $addonVersion = AddonVersion::factory()->create();
    $waiting = VerificationResult::factory()->forAddonVersion($addonVersion)->create(['trigger' => VerificationTrigger::Upload]);
    $otherAddonVersion = VerificationResult::factory()->forAddonVersion(AddonVersion::factory()->create())->create();

    $addonVersion->update(['link' => 'https://example.com/v2.7z']);
    $result = VerificationResult::dispatchFor($addonVersion, VerificationTrigger::LinkUpdated);

    $this->assertModelMissing($waiting);
    $this->assertModelExists($otherAddonVersion);
    expect($result?->download_url)->toBe('https://example.com/v2.7z');
    Queue::assertPushedOn('verification', RunVerificationJob::class);
});

it('never deletes a running check', function (): void {
    Queue::fake();
    $build = ModVersionBuild::factory()->create();
    $running = VerificationResult::factory()->forBuild($build)->running()->create([
        'trigger' => VerificationTrigger::ChecksUpdated,
        'download_url' => 'https://example.com/old.7z',
    ]);

    expect(VerificationResult::dispatchFor($build, VerificationTrigger::LinkUpdated))->toBeNull();

    $this->assertModelExists($running);
    Queue::assertNotPushed(RunVerificationJob::class);
});

it('leaves the waiting retry of a held build in place', function (): void {
    Queue::fake();
    $build = ModVersionBuild::factory()->held()->create();
    $waiting = VerificationResult::factory()->forBuild($build)->create(['trigger' => VerificationTrigger::Retry]);

    expect(VerificationResult::dispatchFor($build, VerificationTrigger::Retry))->toBeNull();

    $this->assertModelExists($waiting);
});

it('sends background re-checks of live builds to their own queue', function (VerificationTrigger $trigger, bool $held, string $queue): void {
    Queue::fake();
    $build = ModVersionBuild::factory()->create(['held_at' => $held ? now() : null]);

    VerificationResult::dispatchFor($build, $trigger);

    Queue::assertPushedOn($queue, RunVerificationJob::class);
})->with([
    'checks updated, live' => [VerificationTrigger::ChecksUpdated, false, 'verification-background'],
    'retry, live' => [VerificationTrigger::Retry, false, 'verification-background'],
    'retry, held' => [VerificationTrigger::Retry, true, 'verification'],
    'changed file, live' => [VerificationTrigger::ChangeDetected, false, 'verification'],
]);

it('moves a held build to the background queue once its retries repeat', function (array $earlier, string $queue): void {
    Queue::fake();
    $build = ModVersionBuild::factory()->held()->create();

    foreach ($earlier as [$trigger, $status, $daysAgo]) {
        VerificationResult::factory()->forBuild($build)->create([
            'trigger' => $trigger,
            'status' => $status,
            'completed_at' => now()->subDays($daysAgo),
        ]);
    }

    VerificationResult::dispatchFor($build, VerificationTrigger::Retry);

    Queue::assertPushedOn($queue, RunVerificationJob::class);
})->with([
    'after a retry that errored' => [[[VerificationTrigger::Retry, VerificationStatus::Error, 0]], 'verification-background'],
    'after another check' => [[
        [VerificationTrigger::Retry, VerificationStatus::Error, 0],
        [VerificationTrigger::LinkUpdated, VerificationStatus::Error, 0],
    ], 'verification'],
    'after a retry that passed' => [[[VerificationTrigger::Retry, VerificationStatus::Passed, 0]], 'verification'],
    'after a retry from before the hold' => [[[VerificationTrigger::Retry, VerificationStatus::Error, 1]], 'verification'],
]);

it('still replaces a waiting check of an old link when a repeated retry is queued', function (): void {
    Queue::fake();
    $build = ModVersionBuild::factory()->held()->create();
    VerificationResult::factory()->forBuild($build)->create([
        'trigger' => VerificationTrigger::Retry,
        'status' => VerificationStatus::Error,
        'completed_at' => now(),
    ]);
    $waiting = VerificationResult::factory()->forBuild($build)->create([
        'trigger' => VerificationTrigger::LinkUpdated,
        'download_url' => 'https://example.com/old.7z',
    ]);

    expect(VerificationResult::dispatchFor($build, VerificationTrigger::Retry))->not->toBeNull();
    $this->assertModelMissing($waiting);
});

it('does not dispatch for a mod version only compatible with SPT versions below the minimum', function (): void {
    Queue::fake();

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['spt_version_constraint' => '~3.9.0']);

    $result = VerificationResult::dispatchFor($modVersion->builds()->first(), VerificationTrigger::Manual);

    expect($result)->toBeNull();
    Queue::assertNotPushed(RunVerificationJob::class);
});

it('does not dispatch for a legacy mod version without an SPT constraint', function (): void {
    Queue::fake();

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create(['spt_version_constraint' => '']);

    $result = VerificationResult::dispatchFor($modVersion->builds()->first(), VerificationTrigger::Manual);

    expect($result)->toBeNull();
    Queue::assertNotPushed(RunVerificationJob::class);
});

it('casts file_tree and details to arrays', function (): void {
    $result = VerificationResult::factory()->create([
        'file_tree' => ['package.json', 'src/mod.ts'],
        'details' => ['download' => ['duration_seconds' => 1.5]],
    ]);

    $result->refresh();

    expect($result->file_tree)->toBe(['package.json', 'src/mod.ts'])
        ->and($result->details)->toBe(['download' => ['duration_seconds' => 1.5]]);
});

it('casts checks to an array and stores the check-suite version', function (): void {
    $checks = [
        ['name' => 'archive_extraction', 'status' => 'passed', 'report_only' => false, 'message' => null, 'data' => []],
    ];

    $result = VerificationResult::factory()->create([
        'checks' => $checks,
        'checks_version' => '3',
    ]);

    $result->refresh();

    expect($result->checks)->toEqual($checks)
        ->and($result->checks_version)->toBe('3');
});

it('leads the display checks with a passed file download check', function (): void {
    $result = VerificationResult::factory()->passed()->withChecks()->create();

    $checks = $result->displayChecks();

    expect($checks)->toHaveCount(2)
        ->and($checks[0]->name)->toBe(VerificationCheckType::FileDownload->value)
        ->and($checks[0]->status)->toBe(VerificationCheckStatus::Passed)
        ->and($checks[1]->name)->toBe(VerificationCheckType::ArchiveExtraction->value);
});

it('builds a failed file download check carrying the failure reason when the download failed', function (): void {
    $result = VerificationResult::factory()->failed('Download returned HTTP 404')->create();

    $checks = $result->displayChecks();

    expect($checks)->toHaveCount(1)
        ->and($checks[0]->name)->toBe(VerificationCheckType::FileDownload->value)
        ->and($checks[0]->status)->toBe(VerificationCheckStatus::Failed)
        ->and($checks[0]->message)->toBe('Download returned HTTP 404');
});

it('synthesizes a failed archive extraction check when a failed run recorded no checks after downloading', function (): void {
    $result = VerificationResult::factory()
        ->failed('Downloaded file is not a ZIP or 7z archive')
        ->create(['download_ok' => true, 'archive_ok' => false]);

    $checks = $result->displayChecks();

    expect($checks)->toHaveCount(2)
        ->and($checks[0]->name)->toBe(VerificationCheckType::FileDownload->value)
        ->and($checks[0]->status)->toBe(VerificationCheckStatus::Passed)
        ->and($checks[1]->name)->toBe(VerificationCheckType::ArchiveExtraction->value)
        ->and($checks[1]->status)->toBe(VerificationCheckStatus::Failed)
        ->and($checks[1]->message)->toBe('Downloaded file is not a ZIP or 7z archive');
});

it('returns no display checks when the run has no recorded download outcome', function (): void {
    $result = VerificationResult::factory()->create();

    expect($result->displayChecks())->toBeEmpty();
});
