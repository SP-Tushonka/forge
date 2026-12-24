<?php

declare(strict_types=1);

use App\Enums\VerificationStatus;
use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\User;
use App\Models\VerificationResult;
use App\Services\Verification\BuildHoldService;
use Livewire\Livewire;

/**
 * @return array{User, ModVersionBuild}
 */
function heldBuildWithOwner(): array
{
    $owner = User::factory()->create();
    $mod = Mod::factory()->create(['owner_id' => $owner->id]);
    $version = ModVersion::factory()->recycle($mod)->create(['spt_version_constraint' => '>=4.0.0']);
    $build = $version->builds()->sole();
    $build->updateQuietly(['held_at' => now()]);

    return [$owner, $build];
}

function heldStatusParams(ModVersionBuild $build): array
{
    return [
        'verifiableId' => $build->id,
        'verifiableType' => ModVersionBuild::class,
        'modalName' => 'build-verification-'.$build->id,
    ];
}

function heldBuildResult(ModVersionBuild $build, string $state): VerificationResult
{
    $factory = VerificationResult::factory()->forBuild($build);

    return match ($state) {
        'pending' => $factory->create(),
        'failed' => $factory->failed()->create([
            'completed_at' => now(),
            'details' => ['checked' => resolve(BuildHoldService::class)->fingerprint($build)],
        ]),
        'errored' => $factory->errored()->create(['completed_at' => now()]),
    };
}

describe('held builds', function (): void {
    it('tells the team why a held build is hidden', function (string $state, string $expected, bool $seeWhy): void {
        [$owner, $build] = heldBuildWithOwner();
        heldBuildResult($build, $state);

        $component = Livewire::actingAs($owner)
            ->test('verification-status', heldStatusParams($build))
            ->assertSee($expected);

        $seeWhy ? $component->assertSee('See why') : $component->assertDontSee('See why');
    })->with([
        'pending' => ['pending', 'Being checked. Goes public when it passes.', false],
        'failed' => ['failed', 'Hidden: failed the file check.', true],
        'error' => ['errored', "Hidden: the check couldn't finish. Trying again within the hour.", false],
    ]);

    it('ignores a failure from before the hold', function (): void {
        [$owner, $build] = heldBuildWithOwner();
        heldBuildResult($build, 'failed')->update(['completed_at' => now()->subHour()]);

        Livewire::actingAs($owner)
            ->test('verification-status', heldStatusParams($build))
            ->assertSee("Hidden: the check couldn't finish.")
            ->assertDontSee('Hidden: failed the file check.');
    });

    it('ignores a failure of the file behind an older link', function (): void {
        [$owner, $build] = heldBuildWithOwner();
        heldBuildResult($build, 'failed');
        $build->updateQuietly(['link' => 'https://example.com/replaced.zip']);

        Livewire::actingAs($owner)
            ->test('verification-status', heldStatusParams($build))
            ->assertSee("Hidden: the check couldn't finish.")
            ->assertDontSee('Hidden: failed the file check.');
    });

    it('tells the addon team, and nobody else, why a held addon version is hidden', function (): void {
        $owner = User::factory()->create();
        $addon = Addon::factory()->create(['owner_id' => $owner->id]);
        $version = AddonVersion::factory()->for($addon)->held()->create();
        $params = [
            'verifiableId' => $version->id,
            'verifiableType' => AddonVersion::class,
            'modalName' => 'addon-version-verification-'.$version->id,
        ];

        Livewire::actingAs(User::factory()->create())
            ->test('verification-status', $params)
            ->assertDontSee('Hidden:');

        Livewire::actingAs($owner)
            ->test('verification-status', $params)
            ->assertSee("Hidden: the check couldn't finish. Trying again within the hour.");
    });

    it('promises no retry for a disabled build', function (): void {
        [$owner, $build] = heldBuildWithOwner();
        $build->updateQuietly(['disabled' => true]);

        Livewire::actingAs($owner)
            ->test('verification-status', heldStatusParams($build))
            ->assertDontSee('Trying again within the hour.');
    });

    it("shows nothing extra to someone who can't manage the build", function (): void {
        [, $build] = heldBuildWithOwner();
        heldBuildResult($build, 'failed');

        Livewire::test('verification-status', heldStatusParams($build))
            ->assertDontSee('Hidden:')
            ->assertDontSee('See why');

        Livewire::actingAs(User::factory()->create())
            ->test('verification-status', heldStatusParams($build))
            ->assertDontSee('Hidden:')
            ->assertDontSee('See why');
    });

    it('refreshes the versions list when the build is released', function (): void {
        [$owner, $build] = heldBuildWithOwner();
        $result = heldBuildResult($build, 'pending');

        $component = Livewire::actingAs($owner)
            ->test('verification-status', heldStatusParams($build))
            ->call('refreshStatus')
            ->assertNotDispatched('mod-builds-updated');

        $build->updateQuietly(['held_at' => null]);
        $result->update(['status' => VerificationStatus::Passed, 'completed_at' => now()]);

        $component->call('refreshStatus')
            ->assertDispatched('mod-builds-updated')
            ->assertDontSee('Being checked.');
    });

    it('refreshes the versions list when a check ends without releasing the build', function (): void {
        [$owner, $build] = heldBuildWithOwner();
        $result = heldBuildResult($build, 'pending');

        $component = Livewire::actingAs($owner)->test('verification-status', heldStatusParams($build));

        $result->update(['status' => VerificationStatus::Error, 'completed_at' => now()]);

        $component->call('refreshStatus')
            ->assertDispatched('mod-builds-updated')
            ->assertSee("Hidden: the check couldn't finish.");
    });
});

describe('verification status badge', function (): void {
    it('shows an unverified badge to the mod owner when no results exist', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        $version = ModVersion::factory()->recycle($mod)->create(['spt_version_constraint' => '>=4.0.0']);
        $build = $version->builds()->first();

        Livewire::actingAs($owner)
            ->test('verification-status', [
                'verifiableId' => $build->id,
                'verifiableType' => ModVersionBuild::class,
                'modalName' => 'version-verification-'.$version->id,
            ])
            ->assertSeeHtml('data-test="verification-status-shield"')
            ->assertSee('Unverified')
            ->assertSuccessful();
    });

    it('shows the latest result status to the mod owner', function (string $state, string $expected): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        $version = ModVersion::factory()->recycle($mod)->create();
        $build = $version->builds()->first();
        VerificationResult::factory()->forBuild($build)->{$state}()->create();

        Livewire::actingAs($owner)
            ->test('verification-status', [
                'verifiableId' => $build->id,
                'verifiableType' => ModVersionBuild::class,
                'modalName' => 'version-verification-'.$version->id,
            ])
            ->assertSee($expected)
            ->assertSuccessful();
    })->with([
        'running' => ['running', 'Running'],
        'passed' => ['passed', 'Passed'],
        'failed' => ['failed', 'Failed'],
        'errored' => ['errored', 'Error'],
    ]);

    it('shows a pending badge for a queued run', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        $version = ModVersion::factory()->recycle($mod)->create();
        $build = $version->builds()->first();
        VerificationResult::factory()->forBuild($build)->create();

        Livewire::actingAs($owner)
            ->test('verification-status', [
                'verifiableId' => $build->id,
                'verifiableType' => ModVersionBuild::class,
                'modalName' => 'version-verification-'.$version->id,
            ])
            ->assertSee('Pending')
            ->assertSuccessful();
    });

    it('keeps the completed status visible while a re-run is queued', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        $version = ModVersion::factory()->recycle($mod)->create();
        $build = $version->builds()->first();
        VerificationResult::factory()->forBuild($build)->passed()->create();
        VerificationResult::factory()->forBuild($build)->create();

        Livewire::actingAs($owner)
            ->test('verification-status', [
                'verifiableId' => $build->id,
                'verifiableType' => ModVersionBuild::class,
                'modalName' => 'version-verification-'.$version->id,
            ])
            ->assertSee('Passed Verification (Re-verification in progress)')
            ->assertSuccessful();
    });

    it('shows a pending badge while a re-run for a different download link is queued', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        $version = ModVersion::factory()->recycle($mod)->create();
        $build = $version->builds()->first();
        VerificationResult::factory()->forBuild($build)->passed()->create(['download_url' => 'https://example.com/old-file.zip']);
        VerificationResult::factory()->forBuild($build)->create();

        Livewire::actingAs($owner)
            ->test('verification-status', [
                'verifiableId' => $build->id,
                'verifiableType' => ModVersionBuild::class,
                'modalName' => 'version-verification-'.$version->id,
            ])
            ->assertSee('Verification Pending')
            ->assertSuccessful();
    });

    it('shows the latest result status to guests', function (): void {
        $version = ModVersion::factory()->create();
        $build = $version->builds()->first();
        VerificationResult::factory()->forBuild($build)->passed()->create();

        Livewire::test('verification-status', [
            'verifiableId' => $build->id,
            'verifiableType' => ModVersionBuild::class,
            'modalName' => 'version-verification-'.$version->id,
        ])
            ->assertSeeHtml('data-test="verification-status-shield"')
            ->assertSee('Passed')
            ->assertSuccessful();
    });

    // Guests get no Echo instance, so the channel is declared only for authenticated users; declaring it for a guest
    // would just log "Laravel Echo cannot be found" once per version card.
    it('shows the active run to guests without declaring the websocket channel', function (): void {
        $version = ModVersion::factory()->create();
        $build = $version->builds()->first();
        VerificationResult::factory()->forBuild($build)->create();

        Livewire::test('verification-status', [
            'verifiableId' => $build->id,
            'verifiableType' => ModVersionBuild::class,
            'modalName' => 'version-verification-'.$version->id,
        ])
            ->assertSeeHtml('data-test="verification-status-shield"')
            ->assertSee('Pending')
            ->assertDontSeeHtml('echo:verification.mod-version-build.'.$build->id.',VerificationResultUpdated')
            ->assertSuccessful();
    });

    it('listens to the websocket channel for an authenticated user', function (): void {
        $version = ModVersion::factory()->create();
        $build = $version->builds()->first();
        VerificationResult::factory()->forBuild($build)->create();

        Livewire::actingAs(User::factory()->create())
            ->test('verification-status', [
                'verifiableId' => $build->id,
                'verifiableType' => ModVersionBuild::class,
                'modalName' => 'version-verification-'.$version->id,
            ])
            ->assertSeeHtml('echo:verification.mod-version-build.'.$build->id.',VerificationResultUpdated')
            ->assertSuccessful();
    });

    it('renders nothing for guests and regular users when the version is unverified', function (): void {
        $version = ModVersion::factory()->create();
        $build = $version->builds()->first();

        Livewire::test('verification-status', [
            'verifiableId' => $build->id,
            'verifiableType' => ModVersionBuild::class,
            'modalName' => 'version-verification-'.$version->id,
        ])
            ->assertDontSeeHtml('data-test="verification-status-shield"')
            ->assertSuccessful();

        Livewire::actingAs(User::factory()->create())
            ->test('verification-status', [
                'verifiableId' => $build->id,
                'verifiableType' => ModVersionBuild::class,
                'modalName' => 'version-verification-'.$version->id,
            ])
            ->assertDontSeeHtml('data-test="verification-status-shield"')
            ->assertSuccessful();
    });

    it('renders nothing for the owner of an unverified version below the minimum SPT version', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        $version = ModVersion::factory()->recycle($mod)->create(['spt_version_constraint' => '~3.9.0']);
        $build = $version->builds()->first();

        Livewire::actingAs($owner)
            ->test('verification-status', [
                'verifiableId' => $build->id,
                'verifiableType' => ModVersionBuild::class,
                'modalName' => 'version-verification-'.$version->id,
            ])
            ->assertDontSeeHtml('data-test="verification-status-shield"')
            ->assertSuccessful();
    });

    it('shows a passed badge to guests when the version passed verification', function (): void {
        $version = ModVersion::factory()->create(['verification_status' => VerificationStatus::Passed]);
        $build = $version->builds()->first();

        Livewire::test('verification-status', [
            'verifiableId' => $build->id,
            'verifiableType' => ModVersionBuild::class,
            'modalName' => 'version-verification-'.$version->id,
        ])
            ->assertSeeHtml('data-test="verification-status-shield"')
            ->assertSee('Passed')
            ->assertSuccessful();
    });

    it('shows a failed version status to guests and regular users', function (): void {
        $version = ModVersion::factory()->create(['verification_status' => VerificationStatus::Failed]);
        $build = $version->builds()->first();

        Livewire::test('verification-status', [
            'verifiableId' => $build->id,
            'verifiableType' => ModVersionBuild::class,
            'modalName' => 'version-verification-'.$version->id,
        ])
            ->assertSeeHtml('data-test="verification-status-shield"')
            ->assertSee('Failed');

        Livewire::actingAs(User::factory()->create())
            ->test('verification-status', [
                'verifiableId' => $build->id,
                'verifiableType' => ModVersionBuild::class,
                'modalName' => 'version-verification-'.$version->id,
            ])
            ->assertSeeHtml('data-test="verification-status-shield"')
            ->assertSee('Failed');
    });

    it('falls back to the denormalized status for the owner when no results exist', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        $version = ModVersion::factory()->recycle($mod)->create(['verification_status' => VerificationStatus::Failed]);
        $build = $version->builds()->first();

        Livewire::actingAs($owner)
            ->test('verification-status', [
                'verifiableId' => $build->id,
                'verifiableType' => ModVersionBuild::class,
                'modalName' => 'version-verification-'.$version->id,
            ])
            ->assertSee('Failed')
            ->assertSuccessful();
    });

    it('listens to the WebSocket channel and refreshes on the verification result update event', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        $version = ModVersion::factory()->recycle($mod)->create();
        $build = $version->builds()->first();
        $result = VerificationResult::factory()->forBuild($build)->create();

        $component = Livewire::actingAs($owner)
            ->test('verification-status', [
                'verifiableId' => $build->id,
                'verifiableType' => ModVersionBuild::class,
                'modalName' => 'version-verification-'.$version->id,
            ])
            ->assertSee('Pending');

        $result->delete();
        VerificationResult::factory()->forBuild($build)->passed()->create();

        $component->dispatch('echo:verification.mod-version-build.'.$build->id.',VerificationResultUpdated')
            ->assertSee('Passed');
    });

    it('refreshes the badge when a verification is submitted for the version', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        $version = ModVersion::factory()->recycle($mod)->create(['spt_version_constraint' => '>=4.0.0']);
        $build = $version->builds()->first();

        $component = Livewire::actingAs($owner)
            ->test('verification-status', [
                'verifiableId' => $build->id,
                'verifiableType' => ModVersionBuild::class,
                'modalName' => 'version-verification-'.$version->id,
            ])
            ->assertSee('Unverified');

        VerificationResult::factory()->forBuild($build)->create();

        $component->dispatch('verification-submitted.mod-version-build-'.$build->id)
            ->assertSee('Pending');
    });

    it('shows the badge to the addon owner and refreshes on the addon event', function (): void {
        $owner = User::factory()->create();
        $addon = Addon::factory()->create(['owner_id' => $owner->id]);
        $version = AddonVersion::factory()->recycle($addon)->create();

        $component = Livewire::actingAs($owner)
            ->test('verification-status', [
                'verifiableId' => $version->id,
                'verifiableType' => AddonVersion::class,
                'modalName' => 'addon-version-verification-'.$version->id,
            ])
            ->assertSeeHtml('data-test="verification-status-shield"')
            ->assertSee('Unverified');

        VerificationResult::factory()->forAddonVersion($version)->create();

        $component->dispatch('verification-submitted.addon-version-'.$version->id)
            ->assertSee('Pending');
    });

    it('shows the status of its own build, not of a newer run on a sibling build', function (): void {
        $version = ModVersion::factory()->create(['spt_version_constraint' => '~4.0.0']);
        $sibling = ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => '~4.1.0']);
        VerificationResult::factory()->forBuild($sibling)->passed()->create();
        VerificationResult::factory()->forBuild($version->builds()->first())->failed()->create();

        Livewire::test('verification-status', [
            'verifiableId' => $sibling->id,
            'verifiableType' => ModVersionBuild::class,
            'modalName' => 'build-verification-'.$sibling->id,
        ])
            ->assertSee('Passed Verification')
            ->assertDontSee('Failed Verification');
    });

    it('rejects unsupported verifiable types', function (string $type): void {
        Livewire::test('verification-status', [
            'verifiableId' => 1,
            'verifiableType' => $type,
            'modalName' => 'bad-type',
        ])->assertNotFound();
    })->with(['User' => User::class, 'ModVersion' => ModVersion::class]);

    it('resolves no version for a ModVersion type kept in a snapshot from before builds', function (): void {
        $addonVersion = AddonVersion::factory()->create();

        $component = Livewire::test('verification-status', [
            'verifiableId' => $addonVersion->id,
            'verifiableType' => AddonVersion::class,
            'modalName' => 'stale-snapshot',
        ])->instance();
        $component->verifiableType = ModVersion::class;

        expect($component->version())->toBeNull();
    });
});
