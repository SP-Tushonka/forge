<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Enums\VerificationStatus;
use App\Jobs\RunVerificationJob;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\SptVersion;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function (): void {
    Queue::fake();
    $this->withoutDefer();
    config()->set('verification.auto_enabled', false);

    Http::fake([
        '*' => Http::response('', 200, [
            'content-type' => 'application/octet-stream',
            'content-disposition' => 'attachment; filename="mod.7z"',
            'content-length' => '1048576',
        ]),
    ]);

    $this->owner = User::factory()->withMfa()->create();
    $this->mod = Mod::factory()->create(['owner_id' => $this->owner->id, 'guid' => 'com.test.mod']);
});

function buildFormVersion(Mod $mod, string $constraint = '~4.1.0'): ModVersion
{
    return ModVersion::factory()->for($mod)->create([
        'spt_version_constraint' => $constraint,
        'published_at' => now()->subDay(),
    ]);
}

it('adds a build to a published version', function (): void {
    $version = buildFormVersion($this->mod);
    $sptVersion = SptVersion::factory()->create(['version' => '3.11.0']);

    Livewire::actingAs($this->owner)
        ->test('mod.build-form', ['modId' => $this->mod->id])
        ->dispatch('open-build-form', versionId: $version->id)
        ->assertSet('showBuildForm', true)
        ->set('link', 'https://example.com/spt3.7z')
        ->set('sptVersionConstraint', '~3.11.0')
        ->set('virusTotalLinks.0.url', 'https://www.virustotal.com/gui/file/spt3')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showBuildForm', false)
        ->assertDispatched('mod-builds-updated');

    $build = $version->builds()->where('spt_version_constraint', '~3.11.0')->sole();

    expect($version->builds()->count())->toBe(2)
        ->and($build->link)->toBe('https://example.com/spt3.7z')
        ->and($build->content_length)->toBe(1048576)
        ->and($build->sptVersions->pluck('id')->all())->toBe([$sptVersion->id])
        ->and($build->virusTotalLinks->pluck('url')->all())->toBe(['https://www.virustotal.com/gui/file/spt3']);
});

it('shows the overlap error while typing', function (): void {
    $version = buildFormVersion($this->mod);

    // Each new SPT version re-resolves every build, so the existing build picks them up.
    foreach (['4.1.0', '4.1.1', '4.1.2'] as $number) {
        SptVersion::factory()->create(['version' => $number]);
    }

    Livewire::actingAs($this->owner)
        ->test('mod.build-form', ['modId' => $this->mod->id])
        ->dispatch('open-build-form', versionId: $version->id)
        ->set('sptVersionConstraint', '^4.1 || ^5.0')
        ->assertHasErrors(['sptVersionConstraint' => 'Overlaps with the SPT 4.1.2 build (4.1.0 – 4.1.2).']);
});

it('edits a build and re-verifies only that build', function (): void {
    $version = buildFormVersion($this->mod);
    $other = ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => '~3.11.0']);
    $build = $version->builds()->whereKeyNot($other->id)->sole();
    $link = 'https://example.com/spt41-v2.7z';

    foreach ([$build, $other] as $existing) {
        $existing->updateQuietly(['verification_status' => VerificationStatus::Passed, 'last_verified_at' => now()]);
    }

    config()->set('verification.auto_enabled', true);
    Queue::fake();

    Livewire::actingAs($this->owner)
        ->test('mod.build-form', ['modId' => $this->mod->id])
        ->dispatch('open-build-form', versionId: $version->id, buildId: $build->id)
        ->assertSet('link', $build->link)
        ->assertSet('sptVersionConstraint', '~4.1.0')
        ->set('link', $link)
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('mod-builds-updated');

    expect($build->refresh())
        ->link->toBe($link)
        ->verification_status->toBeNull()
        ->and($other->refresh())
        ->verification_status->toBe(VerificationStatus::Passed);

    Queue::assertPushed(RunVerificationJob::class, 1);
    Queue::assertPushed(RunVerificationJob::class, fn (RunVerificationJob $job): bool => $job->verificationResult->mod_version_build_id === $build->id);
    Queue::assertNotPushed(RunVerificationJob::class, fn (RunVerificationJob $job): bool => $job->verificationResult->mod_version_build_id === $other->id);
});

it('rejects saving an old build with a range past one minor version until it is fixed', function (): void {
    $version = buildFormVersion($this->mod, '~4.1');
    $build = $version->builds()->sole();

    $component = Livewire::actingAs($this->owner)
        ->test('mod.build-form', ['modId' => $this->mod->id])
        ->dispatch('open-build-form', versionId: $version->id, buildId: $build->id)
        ->set('link', 'https://example.com/spt41-v2.7z')
        ->call('save')
        ->assertHasErrors(['sptVersionConstraint' => 'A range can only cover one SPT minor version. Use ~4.1.0 to cover 4.1.0 and later 4.1 patches.']);

    $component->set('sptVersionConstraint', '~4.1.0')
        ->call('save')
        ->assertHasNoErrors();

    expect($build->refresh()->spt_version_constraint)->toBe('~4.1.0');
});

it('refuses a second build on a legacy version', function (): void {
    $legacy = buildFormVersion($this->mod, '');

    expect($legacy->isLegacy())->toBeTrue()
        ->and($legacy->builds()->sole()->isLegacy())->toBeTrue();

    Livewire::actingAs($this->owner)
        ->test('mod.build-form', ['modId' => $this->mod->id])
        ->dispatch('open-build-form', versionId: $legacy->id)
        ->assertForbidden();

    $regular = buildFormVersion($this->mod, '~4.1.0');

    Livewire::actingAs($this->owner)
        ->test('mod.build-form', ['modId' => $this->mod->id])
        ->dispatch('open-build-form', versionId: $regular->id)
        ->assertSet('showBuildForm', true);
});

it('requires MFA to add a build', function (): void {
    $version = buildFormVersion($this->mod);
    $noMfa = User::factory()->create();
    $withMfa = User::factory()->withMfa()->create();
    $this->mod->addCollaborator($noMfa, [CollaboratorPermission::ManageVersions]);
    $this->mod->addCollaborator($withMfa, [CollaboratorPermission::ManageVersions]);

    Livewire::actingAs($withMfa)
        ->test('mod.build-form', ['modId' => $this->mod->id])
        ->dispatch('open-build-form', versionId: $version->id)
        ->assertSet('showBuildForm', true);

    Livewire::actingAs($noMfa)
        ->test('mod.build-form', ['modId' => $this->mod->id])
        ->dispatch('open-build-form', versionId: $version->id)
        ->assertForbidden();
});

it('asks for a GUID when the range reaches SPT 4.0 and the mod has none', function (): void {
    SptVersion::factory()->create(['version' => '4.0.0']);
    $this->mod->update(['guid' => '']);
    $version = buildFormVersion($this->mod, '~3.11.0');

    $component = Livewire::actingAs($this->owner)
        ->test('mod.build-form', ['modId' => $this->mod->id])
        ->dispatch('open-build-form', versionId: $version->id)
        ->set('link', 'https://example.com/spt4.7z')
        ->set('sptVersionConstraint', '~4.0.0')
        ->set('virusTotalLinks.0.url', 'https://www.virustotal.com/gui/file/spt4');

    expect($component->get('modGuidRequired'))->toBeTrue();

    $component->call('save')->assertHasErrors(['newModGuid' => 'required']);

    $component->set('newModGuid', 'com.test.newmod')
        ->call('save')
        ->assertHasNoErrors();

    expect($this->mod->refresh()->guid)->toBe('com.test.newmod');
});
