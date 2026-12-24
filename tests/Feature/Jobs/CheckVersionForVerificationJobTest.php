<?php

declare(strict_types=1);

use App\Enums\VerificationStatus;
use App\Enums\VerificationTrigger;
use App\Jobs\CheckVersionForVerificationJob;
use App\Jobs\RunVerificationJob;
use App\Models\AddonVersion;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\User;
use App\Models\VerificationResult;
use App\Services\Verification\ChangeDetectionService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

it('dispatches verification job when download link has changed', function (): void {
    Queue::fake([RunVerificationJob::class]);

    Http::fake([
        '*' => Http::response('', 200, [
            'Content-Length' => '99999',
            'ETag' => '"new-etag"',
        ]),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
        'published_at' => now(),
        'disabled' => false,
        'etag' => null,
        'last_verified_at' => null,
        'spt_version_constraint' => '>=4.0.0',
    ]);

    new CheckVersionForVerificationJob(ModVersionBuild::class, $modVersion->builds()->first()->id)->handle(resolve(ChangeDetectionService::class));

    Queue::assertPushed(RunVerificationJob::class);
    expect(VerificationResult::query()->count())->toBe(1)
        ->and(VerificationResult::query()->first())->status->toBe(VerificationStatus::Pending);
});

it('does not dispatch when no change detected', function (): void {
    Queue::fake([RunVerificationJob::class]);

    Http::fake([
        '*' => Http::response('', 200, [
            'Content-Length' => '12345',
            'ETag' => '"same-etag"',
        ]),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
        'published_at' => now(),
        'disabled' => false,
        'content_length' => 12345,
        'etag' => '"same-etag"',
        'last_verified_at' => now(),
        'spt_version_constraint' => '>=4.0.0',
    ]);

    new CheckVersionForVerificationJob(ModVersionBuild::class, $modVersion->builds()->first()->id)->handle(resolve(ChangeDetectionService::class));

    Queue::assertNotPushed(RunVerificationJob::class);
});

it('skips versions that already have a pending verification', function (): void {
    Queue::fake([RunVerificationJob::class]);

    Http::fake([
        '*' => Http::response('', 200, [
            'Content-Length' => '99999',
            'ETag' => '"new-etag"',
        ]),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
        'published_at' => now(),
        'disabled' => false,
        'etag' => null,
        'last_verified_at' => null,
        'spt_version_constraint' => '>=4.0.0',
    ]);

    VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new CheckVersionForVerificationJob(ModVersionBuild::class, $modVersion->builds()->first()->id)->handle(resolve(ChangeDetectionService::class));

    Queue::assertNotPushed(RunVerificationJob::class);
    expect(VerificationResult::query()->count())->toBe(1);
});

it('updates fingerprint columns on the build and mirrors them onto the version when values change', function (): void {
    Queue::fake([RunVerificationJob::class]);

    Http::fake([
        '*' => Http::response('', 200, [
            'Content-Length' => '54321',
            'ETag' => '"fresh-etag"',
            'Last-Modified' => 'Thu, 10 Apr 2025 12:00:00 GMT',
        ]),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
        'published_at' => now(),
        'disabled' => false,
        'etag' => null,
        'last_verified_at' => null,
        'spt_version_constraint' => '>=4.0.0',
    ]);
    $build = $modVersion->builds()->first();

    new CheckVersionForVerificationJob(ModVersionBuild::class, $build->id)->handle(resolve(ChangeDetectionService::class));

    expect($build->refresh())
        ->content_length->toBe(54321)
        ->etag->toBe('"fresh-etag"')
        ->last_modified_header->toBe('Thu, 10 Apr 2025 12:00:00 GMT')
        ->and($modVersion->refresh())
        ->content_length->toBe(54321)
        ->etag->toBe('"fresh-etag"')
        ->last_modified_header->toBe('Thu, 10 Apr 2025 12:00:00 GMT');
});

it('checks a build against its own fingerprint, not its sibling build', function (): void {
    Queue::fake([RunVerificationJob::class]);

    Http::fake([
        'https://example.com/spt41.zip' => Http::response('', 200, ['Content-Length' => '22222', 'ETag' => '"spt41"']),
        '*' => Http::response('', 200, ['Content-Length' => '11111', 'ETag' => '"spt40"']),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/spt40.zip',
        'content_length' => 11111,
        'etag' => '"spt40"',
        'last_verified_at' => now(),
        'spt_version_constraint' => '~4.0.0',
    ]);
    $second = ModVersionBuild::factory()->for($modVersion, 'modVersion')->create([
        'link' => 'https://example.com/spt41.zip',
        'content_length' => 22222,
        'etag' => '"spt41"',
        'last_verified_at' => now(),
        'spt_version_constraint' => '~4.1.0',
    ]);

    new CheckVersionForVerificationJob(ModVersionBuild::class, $second->id)->handle(resolve(ChangeDetectionService::class));

    Queue::assertNotPushed(RunVerificationJob::class);
    expect(VerificationResult::query()->count())->toBe(0);
});

it('skips mod versions only compatible with SPT versions below the minimum without making a request', function (): void {
    Queue::fake([RunVerificationJob::class]);
    Http::fake();

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
        'published_at' => now(),
        'disabled' => false,
        'etag' => null,
        'last_verified_at' => null,
        'spt_version_constraint' => '~3.9.0',
    ]);

    new CheckVersionForVerificationJob(ModVersionBuild::class, $modVersion->builds()->first()->id)->handle(resolve(ChangeDetectionService::class));

    Http::assertNothingSent();
    Queue::assertNotPushed(RunVerificationJob::class);
    expect(VerificationResult::query()->count())->toBe(0);
});

it('silently returns when version does not exist', function (): void {
    Queue::fake([RunVerificationJob::class]);

    new CheckVersionForVerificationJob(ModVersionBuild::class, 99999)->handle(resolve(ChangeDetectionService::class));

    Queue::assertNotPushed(RunVerificationJob::class);
});

it('ignores a check queued for a mod version before builds existed', function (): void {
    Queue::fake([RunVerificationJob::class]);
    Http::fake();

    $modVersion = ModVersion::factory()->create([
        'link' => 'https://example.com/mod.zip',
        'published_at' => now(),
        'spt_version_constraint' => '~4.0.0',
    ]);

    new CheckVersionForVerificationJob(ModVersion::class, $modVersion->id)->handle(resolve(ChangeDetectionService::class));

    Http::assertNothingSent();
    Queue::assertNotPushed(RunVerificationJob::class);
    expect(VerificationResult::query()->count())->toBe(0);
});

it('dispatches verification with the checks updated trigger when the latest completed result is on an older checks version', function (): void {
    Queue::fake([RunVerificationJob::class]);

    Http::fake([
        '*' => Http::response('', 200, [
            'Content-Length' => '12345',
            'ETag' => '"same-etag"',
        ]),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
        'published_at' => now(),
        'disabled' => false,
        'content_length' => 12345,
        'etag' => '"same-etag"',
        'last_verified_at' => now(),
        'spt_version_constraint' => '>=4.0.0',
    ]);

    VerificationResult::factory()->forBuild($modVersion->builds()->first())->passed()->withChecks(version: '3')->create();

    new CheckVersionForVerificationJob(ModVersionBuild::class, $modVersion->builds()->first()->id)->handle(resolve(ChangeDetectionService::class));

    Queue::assertPushed(RunVerificationJob::class);
    expect(VerificationResult::query()->count())->toBe(2)
        ->and(VerificationResult::query()->latest('id')->first())->status->toBe(VerificationStatus::Pending)->trigger->toBe(VerificationTrigger::ChecksUpdated);
});

it('does not dispatch when the latest completed result matches the latest checks version', function (): void {
    Queue::fake([RunVerificationJob::class]);

    Http::fake([
        '*' => Http::response('', 200, [
            'Content-Length' => '12345',
            'ETag' => '"same-etag"',
        ]),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
        'published_at' => now(),
        'disabled' => false,
        'content_length' => 12345,
        'etag' => '"same-etag"',
        'last_verified_at' => now(),
        'spt_version_constraint' => '>=4.0.0',
    ]);

    VerificationResult::factory()
        ->forBuild($modVersion->builds()->first())
        ->passed()
        ->withChecks(version: RunVerificationJob::LATEST_CHECKS_VERSION)
        ->create();

    new CheckVersionForVerificationJob(ModVersionBuild::class, $modVersion->builds()->first()->id)->handle(resolve(ChangeDetectionService::class));

    Queue::assertNotPushed(RunVerificationJob::class);
    expect(VerificationResult::query()->count())->toBe(1);
});

it('does not dispatch when the latest completed result has no checks version', function (): void {
    Queue::fake([RunVerificationJob::class]);

    Http::fake([
        '*' => Http::response('', 200, [
            'Content-Length' => '12345',
            'ETag' => '"same-etag"',
        ]),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
        'published_at' => now(),
        'disabled' => false,
        'content_length' => 12345,
        'etag' => '"same-etag"',
        'last_verified_at' => now(),
        'spt_version_constraint' => '>=4.0.0',
    ]);

    VerificationResult::factory()->forBuild($modVersion->builds()->first())->failed()->create();

    new CheckVersionForVerificationJob(ModVersionBuild::class, $modVersion->builds()->first()->id)->handle(resolve(ChangeDetectionService::class));

    Queue::assertNotPushed(RunVerificationJob::class);
    expect(VerificationResult::query()->count())->toBe(1);
});

it('retries an errored verification once the link is reachable', function (int $status, int $expectedRuns): void {
    Queue::fake([RunVerificationJob::class]);

    Http::fake([
        '*' => Http::response('', $status, [
            'Content-Length' => '12345',
            'ETag' => '"same-etag"',
        ]),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
        'published_at' => now(),
        'disabled' => false,
        'content_length' => 12345,
        'etag' => '"same-etag"',
        'last_verified_at' => now(),
        'spt_version_constraint' => '>=4.0.0',
    ]);

    VerificationResult::factory()->forBuild($modVersion->builds()->first())->errored()->create();

    new CheckVersionForVerificationJob(ModVersionBuild::class, $modVersion->builds()->first()->id)->handle(resolve(ChangeDetectionService::class));

    Queue::assertPushed(RunVerificationJob::class, $expectedRuns);
    expect(VerificationResult::query()->where('trigger', VerificationTrigger::Retry)->count())->toBe($expectedRuns);
})->with([
    'reachable' => [200, 1],
    'still down' => [503, 0],
]);

it('does not retry when a later verification completed after an error', function (): void {
    Queue::fake([RunVerificationJob::class]);

    Http::fake([
        '*' => Http::response('', 200, [
            'Content-Length' => '12345',
            'ETag' => '"same-etag"',
        ]),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
        'published_at' => now(),
        'disabled' => false,
        'content_length' => 12345,
        'etag' => '"same-etag"',
        'last_verified_at' => now(),
        'spt_version_constraint' => '>=4.0.0',
    ]);

    $build = $modVersion->builds()->first();
    VerificationResult::factory()->forBuild($build)->errored()->create();
    VerificationResult::factory()->forBuild($build)->passed()->withChecks(version: RunVerificationJob::LATEST_CHECKS_VERSION)->create();

    new CheckVersionForVerificationJob(ModVersionBuild::class, $build->id)->handle(resolve(ChangeDetectionService::class));

    Queue::assertNotPushed(RunVerificationJob::class);
});

it('does not dispatch for an older checks version when the link is unreachable', function (): void {
    Queue::fake([RunVerificationJob::class]);

    Http::fake([
        '*' => Http::response('', 500),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
        'published_at' => now(),
        'disabled' => false,
        'content_length' => 12345,
        'etag' => '"same-etag"',
        'last_verified_at' => now(),
        'spt_version_constraint' => '>=4.0.0',
    ]);

    VerificationResult::factory()->forBuild($modVersion->builds()->first())->passed()->withChecks(version: '3')->create();

    new CheckVersionForVerificationJob(ModVersionBuild::class, $modVersion->builds()->first()->id)->handle(resolve(ChangeDetectionService::class));

    Queue::assertNotPushed(RunVerificationJob::class);
    expect(VerificationResult::query()->count())->toBe(1);
});

it('dispatches with the change detected trigger when the file changed and the checks version is also outdated', function (): void {
    Queue::fake([RunVerificationJob::class]);

    Http::fake([
        '*' => Http::response('', 200, [
            'Content-Length' => '99999',
            'ETag' => '"new-etag"',
        ]),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
        'published_at' => now(),
        'disabled' => false,
        'content_length' => 12345,
        'etag' => '"old-etag"',
        'last_verified_at' => now(),
        'spt_version_constraint' => '>=4.0.0',
    ]);

    VerificationResult::factory()->forBuild($modVersion->builds()->first())->passed()->withChecks(version: '3')->create();

    new CheckVersionForVerificationJob(ModVersionBuild::class, $modVersion->builds()->first()->id)->handle(resolve(ChangeDetectionService::class));

    Queue::assertPushed(RunVerificationJob::class);
    expect(VerificationResult::query()->count())->toBe(2)
        ->and(VerificationResult::query()->latest('id')->first())->trigger->toBe(VerificationTrigger::ChangeDetected);
});

it('does not dispatch for an older checks version when a fresh pending verification exists', function (): void {
    Queue::fake([RunVerificationJob::class]);

    Http::fake([
        '*' => Http::response('', 200, [
            'Content-Length' => '12345',
            'ETag' => '"same-etag"',
        ]),
    ]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $modVersion = ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
        'published_at' => now(),
        'disabled' => false,
        'content_length' => 12345,
        'etag' => '"same-etag"',
        'last_verified_at' => now(),
        'spt_version_constraint' => '>=4.0.0',
    ]);

    VerificationResult::factory()->forBuild($modVersion->builds()->first())->passed()->withChecks(version: '3')->create();
    VerificationResult::factory()->forBuild($modVersion->builds()->first())->create([
        'status' => VerificationStatus::Pending,
    ]);

    new CheckVersionForVerificationJob(ModVersionBuild::class, $modVersion->builds()->first()->id)->handle(resolve(ChangeDetectionService::class));

    Queue::assertNotPushed(RunVerificationJob::class);
    expect(VerificationResult::query()->count())->toBe(2);
});

it('still checks held addon versions', function (): void {
    Queue::fake([RunVerificationJob::class]);
    Http::fake(['*' => Http::response('', 200, ['Content-Length' => '99999', 'ETag' => '"new-etag"'])]);

    $addonVersion = AddonVersion::factory()->held()->create(['link' => 'https://example.com/addon.zip', 'etag' => '"old-etag"']);

    new CheckVersionForVerificationJob(AddonVersion::class, $addonVersion->id)->handle(resolve(ChangeDetectionService::class));

    expect(VerificationResult::query()->sole())
        ->verifiable_id->toBe($addonVersion->id)
        ->trigger->toBe(VerificationTrigger::ChangeDetected);
    Queue::assertPushed(RunVerificationJob::class, 1);
});

it('leaves a changed file for the next sweep while another check is running', function (): void {
    Queue::fake([RunVerificationJob::class]);
    Http::fake(['*' => Http::response('', 200, ['Content-Length' => '99999', 'ETag' => '"new-etag"'])]);

    $build = ModVersion::factory()->create([
        'link' => 'https://example.com/mod.zip',
        'content_length' => 12345,
        'etag' => '"old-etag"',
        'last_verified_at' => now(),
        'spt_version_constraint' => '>=4.0.0',
    ])->builds()->sole();
    $running = VerificationResult::factory()->forBuild($build)->running()->create();
    $sweep = fn () => new CheckVersionForVerificationJob(ModVersionBuild::class, $build->id)->handle(resolve(ChangeDetectionService::class));

    $sweep();

    Queue::assertNotPushed(RunVerificationJob::class);
    expect($build->fresh())
        ->etag->toBe('"old-etag"')
        ->content_length->toBe(12345);

    $running->update(['status' => VerificationStatus::Passed]);
    $sweep();

    Queue::assertPushed(RunVerificationJob::class, 1);
    expect($build->fresh())
        ->etag->toBe('"new-etag"')
        ->content_length->toBe(99999)
        ->and(VerificationResult::query()->whereKeyNot($running->id)->sole()->trigger)->toBe(VerificationTrigger::ChangeDetected);
});

it('stores the first ETag of an unchanged file without queueing a check', function (): void {
    Queue::fake([RunVerificationJob::class]);
    Http::fake(['*' => Http::response('', 200, ['Content-Length' => '12345', 'ETag' => '"first-etag"'])]);

    $build = ModVersion::factory()->create([
        'link' => 'https://example.com/mod.zip',
        'content_length' => 12345,
        'last_verified_at' => now(),
        'spt_version_constraint' => '>=4.0.0',
    ])->builds()->sole();

    new CheckVersionForVerificationJob(ModVersionBuild::class, $build->id)->handle(resolve(ChangeDetectionService::class));

    Queue::assertNotPushed(RunVerificationJob::class);
    expect($build->fresh()->etag)->toBe('"first-etag"');
});

it('ignores headers it cannot store', function (string $header): void {
    Queue::fake([RunVerificationJob::class]);
    Http::fake(['*' => Http::response('', 200, ['Content-Length' => '12345', 'ETag' => $header, 'Last-Modified' => $header])]);

    $build = ModVersion::factory()->create([
        'link' => 'https://example.com/mod.zip',
        'content_length' => 12345,
        'etag' => '"old-etag"',
        'last_modified_header' => 'Thu, 10 Apr 2025 12:00:00 GMT',
        'last_verified_at' => now(),
        'spt_version_constraint' => '>=4.0.0',
    ])->builds()->sole();

    new CheckVersionForVerificationJob(ModVersionBuild::class, $build->id)->handle(resolve(ChangeDetectionService::class));

    Queue::assertNotPushed(RunVerificationJob::class);
    expect($build->fresh())
        ->etag->toBe('"old-etag"')
        ->last_modified_header->toBe('Thu, 10 Apr 2025 12:00:00 GMT');
})->with([
    'too long' => [str_repeat('x', 256)],
    'not ASCII' => ["\"\u{e9}\""],
]);
