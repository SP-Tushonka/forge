<?php

declare(strict_types=1);

use App\Jobs\CheckVersionForVerificationJob;
use App\Jobs\VerificationSweepJob;
use App\Models\AddonVersion;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

it('dispatches check jobs for published versions with download links', function (): void {
    Queue::fake([CheckVersionForVerificationJob::class]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
        'published_at' => now(),
        'disabled' => false,
    ]);

    (new VerificationSweepJob)->handle();

    Queue::assertPushed(CheckVersionForVerificationJob::class, 1);
});

it('does not dispatch check jobs for disabled versions', function (): void {
    Queue::fake([CheckVersionForVerificationJob::class]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
        'published_at' => now(),
        'disabled' => true,
    ]);

    (new VerificationSweepJob)->handle();

    Queue::assertNotPushed(CheckVersionForVerificationJob::class);
});

it('does not dispatch check jobs for versions without download links', function (): void {
    Queue::fake([CheckVersionForVerificationJob::class]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    ModVersion::factory()->for($mod)->create([
        'link' => '',
        'published_at' => now(),
        'disabled' => false,
    ]);

    (new VerificationSweepJob)->handle();

    Queue::assertNotPushed(CheckVersionForVerificationJob::class);
});

it('dispatches check jobs on the configured change detection queue', function (): void {
    Queue::fake([CheckVersionForVerificationJob::class]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    ModVersion::factory()->for($mod)->create([
        'link' => 'https://example.com/mod.zip',
        'published_at' => now(),
        'disabled' => false,
    ]);

    (new VerificationSweepJob)->handle();

    Queue::assertPushedOn('verification-detection', CheckVersionForVerificationJob::class);
});

it('dispatches check jobs for multiple versions', function (): void {
    Queue::fake([CheckVersionForVerificationJob::class]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    ModVersion::factory()->for($mod)->count(5)->create([
        'link' => 'https://example.com/mod.zip',
        'published_at' => now(),
        'disabled' => false,
    ]);

    (new VerificationSweepJob)->handle();

    Queue::assertPushed(CheckVersionForVerificationJob::class, 5);
});

it('sweeps enabled builds of published versions only', function (): void {
    Queue::fake([CheckVersionForVerificationJob::class]);

    $mod = Mod::factory()->for(User::factory(), 'owner')->create();
    $published = ModVersion::factory()->for($mod)->create(['published_at' => now(), 'spt_version_constraint' => '~4.0.0']);
    $enabled = $published->builds()->first();
    ModVersionBuild::factory()->for($published, 'modVersion')->disabled()->create(['spt_version_constraint' => '~4.1.0']);
    ModVersionBuild::factory()->for($published, 'modVersion')->create(['link' => '', 'spt_version_constraint' => '~4.2.0']);
    ModVersion::factory()->for($mod)->create(['published_at' => null]);
    ModVersion::factory()->for($mod)->create(['published_at' => now()->addDay()]);
    ModVersion::factory()->for($mod)->disabled()->create(['published_at' => now()]);

    (new VerificationSweepJob)->handle();

    Queue::assertPushed(CheckVersionForVerificationJob::class, 1);
    Queue::assertPushed(
        CheckVersionForVerificationJob::class,
        fn (CheckVersionForVerificationJob $job): bool => $job->modelClass === ModVersionBuild::class && $job->versionId === $enabled->id,
    );
});

it('still checks held addon versions', function (): void {
    Queue::fake([CheckVersionForVerificationJob::class]);
    $addonVersion = AddonVersion::factory()->held()->create(['published_at' => now()->subDay()]);

    (new VerificationSweepJob)->handle();

    Queue::assertPushed(
        CheckVersionForVerificationJob::class,
        fn (CheckVersionForVerificationJob $job): bool => $job->modelClass === AddonVersion::class && $job->versionId === $addonVersion->id,
    );
});

it('skips addon versions scheduled for later', function (): void {
    Queue::fake([CheckVersionForVerificationJob::class]);
    AddonVersion::factory()->create(['published_at' => now()->addDay()]);

    (new VerificationSweepJob)->handle();

    Queue::assertNotPushed(CheckVersionForVerificationJob::class);
});
