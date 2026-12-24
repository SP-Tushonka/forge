<?php

declare(strict_types=1);

use App\Enums\VerificationTrigger;
use App\Jobs\RunVerificationJob;
use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\User;
use App\Models\VerificationResult;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Number;
use Livewire\Livewire;

describe('verification details', function (): void {
    it('renders passed verification details', function (): void {
        $version = ModVersion::factory()->create();
        $build = $version->builds()->first();
        $result = VerificationResult::factory()->forBuild($build)->passed()->create();

        Livewire::withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->assertSee('File Verification')
            ->assertSee('Passed')
            ->assertSee($result->download_url)
            ->assertSee(Number::fileSize($result->downloaded_size, precision: 2))
            ->assertSee($result->downloaded_sha256)
            ->assertSee('package.json')
            ->assertSee('src')
            ->assertSee('README.md')
            ->assertSuccessful();
    });

    it('renders the per-check results', function (): void {
        $version = ModVersion::factory()->create();
        $build = $version->builds()->first();
        VerificationResult::factory()->forBuild($build)->passed()->withChecks([
            ['name' => 'archive_extraction', 'status' => 'passed', 'report_only' => false, 'message' => null, 'data' => []],
            ['name' => 'manifest_present', 'status' => 'failed', 'report_only' => true, 'message' => 'No manifest found', 'data' => []],
        ], '4')->create();

        Livewire::withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->assertSee('Checks')
            ->assertSee('Archive Extraction')
            ->assertSee('archive_extraction')
            ->assertSee('Confirms the uploaded archive can be opened')
            ->assertSee('Manifest Present')
            ->assertSee('manifest_present')
            ->assertSee('Report only')
            ->assertSee('No manifest found')
            ->assertSuccessful();
    });

    it('shows a passed file download check when the result has no stored checks', function (): void {
        $version = ModVersion::factory()->create();
        $build = $version->builds()->first();
        VerificationResult::factory()->forBuild($build)->passed()->create();

        Livewire::withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->assertSee('Checks')
            ->assertSee('File Download')
            ->assertSee('file_download')
            ->assertSuccessful();
    });

    it('shows the file download check first among the stored checks', function (): void {
        $version = ModVersion::factory()->create();
        $build = $version->builds()->first();
        VerificationResult::factory()->forBuild($build)->passed()->withChecks()->create(['download_ok' => true]);

        Livewire::withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->assertSeeInOrder(['file_download', 'archive_extraction'])
            ->assertSuccessful();
    });

    it('shows the latest failed result to guests even when an older run passed', function (): void {
        $version = ModVersion::factory()->create();
        $build = $version->builds()->first();
        $passed = VerificationResult::factory()->forBuild($build)->passed()->create();
        VerificationResult::factory()->forBuild($build)->failed('Internal failure diagnostics')->create();

        Livewire::withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->assertSee('Failed')
            ->assertSee('Internal failure diagnostics')
            ->assertDontSee($passed->downloaded_sha256)
            ->assertSuccessful();
    });

    it('keeps the completed result visible to guests when a newer pending run exists', function (): void {
        $version = ModVersion::factory()->create();
        $build = $version->builds()->first();
        $passed = VerificationResult::factory()->forBuild($build)->passed()->create();
        VerificationResult::factory()->forBuild($build)->create();

        Livewire::withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->assertSee('Passed')
            ->assertSee($passed->downloaded_sha256)
            ->assertSee('A new verification run is queued at position 1.')
            ->assertSuccessful();
    });

    it('shows an in-progress banner with the completed result while a re-run is running', function (): void {
        $version = ModVersion::factory()->create();
        $build = $version->builds()->first();
        $passed = VerificationResult::factory()->forBuild($build)->passed()->create();
        VerificationResult::factory()->forBuild($build)->running()->create();

        Livewire::withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->assertSee('Passed')
            ->assertSee($passed->downloaded_sha256)
            ->assertSee('A new verification run is in progress.')
            ->assertSuccessful();
    });

    it('hides the resubmit button from the mod owner while a re-run is active', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        $version = ModVersion::factory()->recycle($mod)->create();
        $build = $version->builds()->first();
        VerificationResult::factory()->forBuild($build)->passed()->create();
        VerificationResult::factory()->forBuild($build)->create();

        $this->actingAs($owner);

        Livewire::withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->assertSee('Passed')
            ->assertDontSee('Resubmit Verification')
            ->assertSuccessful();
    });

    it('shows the pending run instead of a completed result for a different download link', function (): void {
        $version = ModVersion::factory()->create();
        $build = $version->builds()->first();
        $passed = VerificationResult::factory()->forBuild($build)->passed()->create(['download_url' => 'https://example.com/old-file.zip']);
        VerificationResult::factory()->forBuild($build)->create();

        Livewire::withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->assertSee('Pending')
            ->assertSee('This panel updates automatically.')
            ->assertDontSee($passed->downloaded_sha256)
            ->assertSuccessful();
    });

    it('shows a fallback message when no results exist', function (): void {
        $version = ModVersion::factory()->create();
        $build = $version->builds()->first();

        Livewire::withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->assertSee('Verification details are currently unavailable.')
            ->assertSuccessful();
    });

    it('shows the failed result to regular users', function (): void {
        $version = ModVersion::factory()->create();
        $build = $version->builds()->first();
        VerificationResult::factory()->forBuild($build)->failed('Download returned HTTP 404')->create();

        $this->actingAs(User::factory()->create());

        Livewire::withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->assertSee('Failed')
            ->assertSee('Download returned HTTP 404')
            ->assertSuccessful();
    });

    it('shows the failed result to the mod owner as a synthesized download check', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        $version = ModVersion::factory()->recycle($mod)->create();
        $build = $version->builds()->first();
        VerificationResult::factory()->forBuild($build)->failed('Download returned HTTP 404')->create();

        $this->actingAs($owner);

        Livewire::withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->assertSee('Failed')
            ->assertSee('Checks')
            ->assertSee('File Download')
            ->assertSee('file_download')
            ->assertSee('Confirms the download URL serves the mod archive file directly.')
            ->assertSee('Download returned HTTP 404')
            ->assertSuccessful();
    });

    it('synthesizes an archive extraction check when the run failed after downloading', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        $version = ModVersion::factory()->recycle($mod)->create();
        $build = $version->builds()->first();
        VerificationResult::factory()->forBuild($build)
            ->failed('Downloaded file is not a ZIP or 7z archive')
            ->create(['download_ok' => true, 'archive_ok' => false]);

        $this->actingAs($owner);

        Livewire::withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->assertSee('Downloaded file is not a ZIP or 7z archive')
            ->assertSeeInOrder(['file_download', 'archive_extraction'])
            ->assertSuccessful();
    });

    it('renders the stored checks for a failed run behind the file download check', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        $version = ModVersion::factory()->recycle($mod)->create();
        $build = $version->builds()->first();
        VerificationResult::factory()->forBuild($build)
            ->failed('mod_structure: No mod files found')
            ->withChecks([
                ['name' => 'archive_extraction', 'status' => 'passed', 'report_only' => false, 'message' => null, 'data' => []],
                ['name' => 'mod_structure', 'status' => 'failed', 'report_only' => false, 'message' => 'No mod files found', 'data' => []],
            ])
            ->create(['download_ok' => true]);

        $this->actingAs($owner);

        Livewire::withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->assertSee('No mod files found')
            ->assertSeeInOrder(['file_download', 'archive_extraction', 'mod_structure'])
            ->assertSuccessful();
    });

    it('shows the failed result to an additional author', function (): void {
        $author = User::factory()->create();
        $mod = Mod::factory()->create();
        $mod->addCollaborator($author);

        $version = ModVersion::factory()->recycle($mod)->create();
        $build = $version->builds()->first();
        VerificationResult::factory()->forBuild($build)->failed()->create();

        $this->actingAs($author);

        Livewire::withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->assertSee('Failed')
            ->assertSuccessful();
    });

    it('shows the failed result to moderators', function (): void {
        $version = ModVersion::factory()->create();
        $build = $version->builds()->first();
        VerificationResult::factory()->forBuild($build)->failed()->create();

        $this->actingAs(User::factory()->moderator()->create());

        Livewire::withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->assertSee('Failed')
            ->assertSuccessful();
    });

    it('shows the latest failed result to the mod owner even when an older passed result exists', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        $version = ModVersion::factory()->recycle($mod)->create();
        $build = $version->builds()->first();
        $passed = VerificationResult::factory()->forBuild($build)->passed()->create();
        VerificationResult::factory()->forBuild($build)->failed('Download returned HTTP 404')->create();

        $this->actingAs($owner);

        Livewire::withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->assertSee('Failed')
            ->assertSee('Download returned HTTP 404')
            ->assertDontSee($passed->downloaded_sha256)
            ->assertSuccessful();
    });

    it('shows a message when the file tree is empty', function (): void {
        $version = ModVersion::factory()->create();
        $build = $version->builds()->first();
        VerificationResult::factory()->forBuild($build)->passed()->create(['file_tree' => []]);

        Livewire::withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->assertSee('No file listing available.')
            ->assertSuccessful();
    });

    it('shows the result of its own build, not a newer one of a sibling build', function (): void {
        $version = ModVersion::factory()->create(['spt_version_constraint' => '~4.0.0']);
        $sibling = ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => '~4.1.0']);
        $own = VerificationResult::factory()->forBuild($sibling)->passed()->create();
        $other = VerificationResult::factory()->forBuild($version->builds()->first())->passed()->create();

        Livewire::withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $sibling->id, 'verifiableType' => ModVersionBuild::class])
            ->assertSee($own->downloaded_sha256)
            ->assertSee($sibling->link)
            ->assertDontSee($other->downloaded_sha256)
            ->assertSuccessful();
    });

    it('rejects unsupported verifiable types', function (string $type): void {
        Livewire::withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => 1, 'verifiableType' => $type])
            ->assertNotFound();
    })->with(['User' => User::class, 'ModVersion' => ModVersion::class]);

    it('resolves no version for a ModVersion type kept in a snapshot from before builds', function (): void {
        $addonVersion = AddonVersion::factory()->create();

        $component = Livewire::withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $addonVersion->id, 'verifiableType' => AddonVersion::class])
            ->instance();
        $component->verifiableType = ModVersion::class;

        expect($component->verifiable())->toBeNull();
    });

    it('displays a placeholder while lazy loading', function (): void {
        $version = ModVersion::factory()->create();
        $build = $version->builds()->first();
        VerificationResult::factory()->forBuild($build)->passed()->create();

        $component = Livewire::test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->instance();
        $placeholder = $component->placeholder();

        expect($placeholder->render())->toContain('data-flux-skeleton');
    });
});

describe('addon verification details', function (): void {
    it('renders passed verification details for an addon version', function (): void {
        $version = AddonVersion::factory()->create();
        $result = VerificationResult::factory()->forAddonVersion($version)->passed()->create();

        Livewire::withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $version->id, 'verifiableType' => AddonVersion::class])
            ->assertSee('File Verification')
            ->assertSee('Passed')
            ->assertSee($result->download_url)
            ->assertSuccessful();
    });

    it('shows the failed result to the addon owner', function (): void {
        $owner = User::factory()->create();
        $addon = Addon::factory()->create(['owner_id' => $owner->id]);
        $version = AddonVersion::factory()->recycle($addon)->create();
        VerificationResult::factory()->forAddonVersion($version)->failed('Download returned HTTP 404')->create();

        Livewire::actingAs($owner)
            ->withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $version->id, 'verifiableType' => AddonVersion::class])
            ->assertSee('Failed')
            ->assertSee('Download returned HTTP 404')
            ->assertSuccessful();
    });

    it('shows the failed result to regular users', function (): void {
        $version = AddonVersion::factory()->create();
        VerificationResult::factory()->forAddonVersion($version)->failed('Download returned HTTP 404')->create();

        Livewire::actingAs(User::factory()->create())
            ->withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $version->id, 'verifiableType' => AddonVersion::class])
            ->assertSee('Failed')
            ->assertSee('Download returned HTTP 404')
            ->assertSuccessful();
    });
});

describe('live progress', function (): void {
    it('shows the in-progress panel with a queue position for a pending run', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        $version = ModVersion::factory()->recycle($mod)->create();
        $build = $version->builds()->first();
        VerificationResult::factory()->create();
        VerificationResult::factory()->forBuild($build)->create();

        Livewire::actingAs($owner)
            ->withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->assertSee('Pending')
            ->assertSee('Position in queue')
            ->assertSee('This panel updates automatically.')
            ->assertSeeHtml('data-test="verification-progress"')
            ->assertSeeHtml('echo:verification.mod-version-build.'.$build->id.',VerificationResultUpdated')
            ->assertDontSeeHtml('data-test="verification-submit-button"')
            ->assertSuccessful();
    });

    it("leaves waiting background re-checks out of a new upload's queue position", function (VerificationTrigger $trigger, int $position): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        $version = ModVersion::factory()->recycle($mod)->create();
        $build = $version->builds()->first();
        VerificationResult::factory()->create(['trigger' => VerificationTrigger::ChecksUpdated]);
        VerificationResult::factory()->create(['trigger' => VerificationTrigger::Retry]);
        VerificationResult::factory()->create(['trigger' => VerificationTrigger::Upload]);
        VerificationResult::factory()->forBuild($build)->create(['trigger' => $trigger]);

        $component = Livewire::actingAs($owner)
            ->withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->instance();

        expect($component->queuePosition)->toBe($position);
    })->with([
        'upload' => [VerificationTrigger::Upload, 2],
        'background re-check' => [VerificationTrigger::ChecksUpdated, 4],
    ]);

    it('shows the in-progress panel without a queue position for a running run', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        $version = ModVersion::factory()->recycle($mod)->create();
        $build = $version->builds()->first();
        VerificationResult::factory()->forBuild($build)->running()->create();

        Livewire::actingAs($owner)
            ->withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->assertSee('Running')
            ->assertSee('Started')
            ->assertDontSee('Position in queue')
            ->assertSeeHtml('echo:verification.mod-version-build.'.$build->id.',VerificationResultUpdated')
            ->assertSuccessful();
    });

    it('shows the error result to the mod owner', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        $version = ModVersion::factory()->recycle($mod)->create();
        $build = $version->builds()->first();
        VerificationResult::factory()->forBuild($build)->errored()->create();

        Livewire::actingAs($owner)
            ->withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->assertSee('Error')
            ->assertSeeHtml('echo:verification.mod-version-build.'.$build->id.',VerificationResultUpdated')
            ->assertSuccessful();
    });

    // Guests get no Echo instance, so the channel is declared only for authenticated users; declaring it for a guest
    // would just log "Laravel Echo cannot be found".
    it('shows active runs to guests without declaring the web socket channel', function (): void {
        $version = ModVersion::factory()->create();
        $build = $version->builds()->first();
        VerificationResult::factory()->forBuild($build)->create();

        Livewire::withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->assertSee('Pending')
            ->assertDontSeeHtml('echo:verification.mod-version-build.'.$build->id.',VerificationResultUpdated')
            ->assertSuccessful();
    });
});

describe('manual submission from the flyout', function (): void {
    it('shows a resubmit button to the mod owner when a result exists', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        $version = ModVersion::factory()->recycle($mod)->create(['spt_version_constraint' => '>=4.0.0']);
        $build = $version->builds()->first();
        VerificationResult::factory()->forBuild($build)->passed()->create();

        Livewire::actingAs($owner)
            ->withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->assertSeeHtml('data-test="verification-submit-button"')
            ->assertSee('Resubmit Verification')
            ->assertSuccessful();
    });

    it('shows a submit button to the mod owner when no result exists', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        $version = ModVersion::factory()->recycle($mod)->create(['spt_version_constraint' => '>=4.0.0']);
        $build = $version->builds()->first();

        Livewire::actingAs($owner)
            ->withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->assertSeeHtml('data-test="verification-submit-button"')
            ->assertSee('Submit for Verification')
            ->assertSuccessful();
    });

    it('hides the submit button from guests and regular users', function (): void {
        $version = ModVersion::factory()->create(['spt_version_constraint' => '>=4.0.0']);
        $build = $version->builds()->first();
        VerificationResult::factory()->forBuild($build)->passed()->create();

        Livewire::withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->assertDontSeeHtml('data-test="verification-submit-button"');

        Livewire::actingAs(User::factory()->create())
            ->withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->assertDontSeeHtml('data-test="verification-submit-button"');
    });

    it('hides the submit button for mod versions below the minimum SPT version', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        $version = ModVersion::factory()->recycle($mod)->create(['spt_version_constraint' => '~3.9.0']);
        $build = $version->builds()->first();

        Livewire::actingAs($owner)
            ->withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->assertDontSeeHtml('data-test="verification-submit-button"');
    });

    it('queues a manual verification run when the owner submits', function (): void {
        Queue::fake();
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        $version = ModVersion::factory()->recycle($mod)->create(['spt_version_constraint' => '>=4.0.0']);
        $build = $version->builds()->first();

        Livewire::actingAs($owner)
            ->withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->call('submit')
            ->assertDispatched('verification-submitted.mod-version-build-'.$build->id)
            ->assertSee('Pending')
            ->assertSee('This panel updates automatically.');

        Queue::assertPushed(RunVerificationJob::class);

        expect(VerificationResult::query()
            ->where('verifiable_type', ModVersion::class)
            ->where('verifiable_id', $version->id)
            ->where('mod_version_build_id', $build->id)
            ->where('trigger', VerificationTrigger::Manual)
            ->exists())->toBeTrue();
    });

    it('queues a manual verification for an unpublished version of an unpublished mod', function (): void {
        Queue::fake();
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id, 'published_at' => null]);
        $version = ModVersion::factory()->recycle($mod)->create([
            'published_at' => null,
            'spt_version_constraint' => '>=4.0.0',
        ]);
        $build = $version->builds()->first();

        Livewire::actingAs($owner)
            ->withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->call('submit');

        expect(VerificationResult::query()->count())->toBe(1);
    });

    it('queues a manual verification for an addon version', function (): void {
        Queue::fake();
        $owner = User::factory()->create();
        $addon = Addon::factory()->create(['owner_id' => $owner->id]);
        $version = AddonVersion::factory()->recycle($addon)->create();

        Livewire::actingAs($owner)
            ->withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $version->id, 'verifiableType' => AddonVersion::class])
            ->call('submit')
            ->assertDispatched('verification-submitted.addon-version-'.$version->id);

        expect(VerificationResult::query()
            ->where('verifiable_type', AddonVersion::class)
            ->where('verifiable_id', $version->id)
            ->exists())->toBeTrue();
    });

    it('forbids submission from users who are not authors', function (): void {
        Queue::fake();
        $version = ModVersion::factory()->create(['spt_version_constraint' => '>=4.0.0']);
        $build = $version->builds()->first();

        Livewire::actingAs(User::factory()->create())
            ->withoutLazyLoading()
            ->test('verification-details', ['verifiableId' => $build->id, 'verifiableType' => ModVersionBuild::class])
            ->call('submit')
            ->assertForbidden();

        expect(VerificationResult::query()->count())->toBe(0);
    });
});
