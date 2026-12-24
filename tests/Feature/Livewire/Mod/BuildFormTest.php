<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Enums\VerificationStatus;
use App\Enums\VerificationTrigger;
use App\Jobs\RunVerificationJob;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\SptVersion;
use App\Models\User;
use App\Models\VerificationResult;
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

it('publishes a build for an old SPT version without a check', function (): void {
    $version = buildFormVersion($this->mod);
    config()->set('verification.auto_enabled', true);

    Livewire::actingAs($this->owner)
        ->test('mod.build-form', ['modId' => $this->mod->id])
        ->dispatch('open-build-form', versionId: $version->id)
        ->set('link', 'https://example.com/spt3.7z')
        ->set('sptVersionConstraint', '~3.11.0')
        ->set('virusTotalLinks.0.url', 'https://www.virustotal.com/gui/file/spt3')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? '') === 'The build is now listed under version '.$version->version.'.');

    expect($version->builds()->where('spt_version_constraint', '~3.11.0')->sole()->isHeld())->toBeFalse()
        ->and(VerificationResult::query()->count())->toBe(0);
});

it('releases a build that failed its check when it moves to an old SPT version', function (): void {
    $version = buildFormVersion($this->mod);
    $build = $version->builds()->sole();
    $build->updateQuietly(['held_at' => now(), 'verification_status' => VerificationStatus::Failed]);
    config()->set('verification.auto_enabled', true);

    Livewire::actingAs($this->owner)
        ->test('mod.build-form', ['modId' => $this->mod->id])
        ->dispatch('open-build-form', versionId: $version->id, buildId: $build->id)
        ->set('sptVersionConstraint', '~3.11.0')
        ->set('virusTotalLinks.0.url', 'https://www.virustotal.com/gui/file/spt3')
        ->call('save')
        ->assertHasNoErrors();

    expect($build->refresh())
        ->spt_version_constraint->toBe('~3.11.0')
        ->held_at->toBeNull()
        ->verification_status->toBeNull();
});

it('saves other details of an old build without testing its dead link', function (): void {
    $version = buildFormVersion($this->mod, '~3.11.0');
    $build = $version->builds()->sole();
    config()->set('verification.auto_enabled', true);

    Livewire::actingAs($this->owner)
        ->test('mod.build-form', ['modId' => $this->mod->id])
        ->dispatch('open-build-form', versionId: $version->id, buildId: $build->id)
        ->set('virusTotalLinks.0.url', 'https://www.virustotal.com/gui/file/updated')
        ->call('save')
        ->assertHasNoErrors();

    Http::assertNothingSent();

    expect($build->refresh()->isHeld())->toBeFalse()
        ->and($build->virusTotalLinks()->pluck('url')->all())->toBe(['https://www.virustotal.com/gui/file/updated']);
});

it('changes the link of an old build without hiding it', function (): void {
    $version = buildFormVersion($this->mod, '~3.11.0');
    $build = $version->builds()->sole();
    config()->set('verification.auto_enabled', true);

    Livewire::actingAs($this->owner)
        ->test('mod.build-form', ['modId' => $this->mod->id])
        ->dispatch('open-build-form', versionId: $version->id, buildId: $build->id)
        ->set('link', 'https://example.com/replacement.7z')
        ->set('virusTotalLinks.0.url', 'https://www.virustotal.com/gui/file/replacement')
        ->call('save')
        ->assertHasNoErrors();

    expect($build->refresh())
        ->link->toBe('https://example.com/replacement.7z')
        ->held_at->toBeNull()
        ->and(VerificationResult::query()->count())->toBe(0);
});

it('holds an old build that moves to SPT 4', function (): void {
    $version = buildFormVersion($this->mod, '~3.11.0');
    $build = $version->builds()->sole();
    config()->set('verification.auto_enabled', true);

    Livewire::actingAs($this->owner)
        ->test('mod.build-form', ['modId' => $this->mod->id])
        ->dispatch('open-build-form', versionId: $version->id, buildId: $build->id)
        ->set('sptVersionConstraint', '~4.0.0')
        ->set('link', 'https://example.com/spt4.7z')
        ->set('virusTotalLinks.0.url', 'https://www.virustotal.com/gui/file/'.str_repeat('a', 64))
        ->call('save')
        ->assertHasNoErrors();

    expect($build->refresh())
        ->link->toBe('https://example.com/spt4.7z')
        ->spt_version_constraint->toBe('~4.0.0')
        ->content_length->toBe(1048576)
        ->and($build->isHeld())->toBeTrue();
});

it('asks for a GUID for an unreleased SPT 4 range', function (): void {
    $this->mod->update(['guid' => '']);
    $version = buildFormVersion($this->mod, '~3.11.0');

    $component = Livewire::actingAs($this->owner)
        ->test('mod.build-form', ['modId' => $this->mod->id])
        ->dispatch('open-build-form', versionId: $version->id)
        ->set('link', 'https://example.com/spt49.7z')
        ->set('sptVersionConstraint', '~4.9.0')
        ->set('virusTotalLinks.0.url', 'https://www.virustotal.com/gui/file/spt49');

    expect($component->get('modGuidRequired'))->toBeTrue();

    $component->call('save')->assertHasErrors(['newModGuid' => 'required']);
});

it('keeps the stored size when the link is unchanged', function (): void {
    $version = buildFormVersion($this->mod);
    $build = $version->builds()->sole();
    $build->updateQuietly(['content_length' => 123]);

    Livewire::actingAs($this->owner)
        ->test('mod.build-form', ['modId' => $this->mod->id])
        ->dispatch('open-build-form', versionId: $version->id, buildId: $build->id)
        ->set('virusTotalLinks.0.url', 'https://www.virustotal.com/gui/file/updated')
        ->call('save')
        ->assertHasNoErrors();

    Http::assertNothingSent();

    expect($build->refresh()->content_length)->toBe(123);
});

it('says a held build goes public once it passes', function (): void {
    $version = buildFormVersion($this->mod);
    config()->set('verification.auto_enabled', true);

    Livewire::actingAs($this->owner)
        ->test('mod.build-form', ['modId' => $this->mod->id])
        ->dispatch('open-build-form', versionId: $version->id)
        ->set('link', 'https://example.com/spt40.7z')
        ->set('sptVersionConstraint', '~4.0.0')
        ->set('virusTotalLinks.0.url', 'https://www.virustotal.com/gui/file/'.str_repeat('a', 64))
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? '') === 'It goes public once it passes the file check.');
});

it('refuses to open or save the build form while the build is checked', function (): void {
    $version = buildFormVersion($this->mod);
    $build = $version->builds()->sole();
    $link = $build->link;
    $scans = $build->virusTotalLinks()->pluck('url')->all();

    $component = Livewire::actingAs($this->owner)
        ->test('mod.build-form', ['modId' => $this->mod->id])
        ->dispatch('open-build-form', versionId: $version->id, buildId: $build->id)
        ->set('link', 'https://example.com/replacement.7z')
        ->set('virusTotalLinks.0.url', 'https://www.virustotal.com/gui/file/replacement');

    VerificationResult::factory()->forBuild($build)->create(['trigger' => VerificationTrigger::Upload]);

    $component->call('save')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? '') === 'Being checked, try again in a moment.')
        ->assertNotDispatched('mod-builds-updated');

    Livewire::actingAs($this->owner)
        ->test('mod.build-form', ['modId' => $this->mod->id])
        ->dispatch('open-build-form', versionId: $version->id, buildId: $build->id)
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? '') === 'Being checked, try again in a moment.')
        ->assertSet('showBuildForm', false);

    Http::assertNothingSent();

    expect($build->refresh()->link)->toBe($link)
        ->and($build->virusTotalLinks()->pluck('url')->all())->toBe($scans);
});

it('lets staff open the build form during a check', function (): void {
    $version = buildFormVersion($this->mod);
    $build = $version->builds()->sole();
    VerificationResult::factory()->forBuild($build)->create(['trigger' => VerificationTrigger::Upload]);

    Livewire::actingAs(User::factory()->moderator()->create())
        ->test('mod.build-form', ['modId' => $this->mod->id])
        ->dispatch('open-build-form', versionId: $version->id, buildId: $build->id)
        ->assertSet('showBuildForm', true);
});

it('unlocks an hour after a stuck check was queued', function (): void {
    $version = buildFormVersion($this->mod);
    $build = $version->builds()->sole();
    VerificationResult::factory()->forBuild($build)->running()->create(['trigger' => VerificationTrigger::Upload]);

    $this->travel(61)->minutes();

    Livewire::actingAs($this->owner)
        ->test('mod.build-form', ['modId' => $this->mod->id])
        ->dispatch('open-build-form', versionId: $version->id, buildId: $build->id)
        ->assertSet('showBuildForm', true);
});

describe('VirusTotal links', function (): void {
    beforeEach(function (): void {
        $this->version = buildFormVersion($this->mod);
        $this->build = $this->version->builds()->sole();
        $this->scan = $this->build->virusTotalLinks()->sole()->url;
        config()->set('verification.auto_enabled', true);

        $this->openForm = fn (?int $buildId = null) => Livewire::actingAs($this->owner)
            ->test('mod.build-form', ['modId' => $this->mod->id])
            ->dispatch('open-build-form', versionId: $this->version->id, buildId: $buildId);
    });

    it('refuses a web address scan for a build the checker covers', function (): void {
        $component = ($this->openForm)()
            ->set('link', 'https://example.com/spt40.7z')
            ->set('sptVersionConstraint', '~4.0.0')
            ->set('virusTotalLinks.0.url', 'https://www.virustotal.com/gui/url/'.str_repeat('a', 64))
            ->call('save')
            ->assertHasErrors('virusTotalLinks.0.url');

        expect($component->errors()->first('virusTotalLinks.0.url'))
            ->toBe('Link to the finished scan of your file. The address looks like https://www.virustotal.com/gui/file/ followed by 64 characters.')
            ->and($this->version->builds()->count())->toBe(1);
    });

    it('keeps an old link that is already saved on the build', function (): void {
        $url = 'https://www.virustotal.com/gui/file-analysis/abc123';
        $this->build->virusTotalLinks()->update(['url' => $url]);

        ($this->openForm)($this->build->id)
            ->set('sptVersionConstraint', '>=4.1.0 <4.2.0')
            ->call('save')
            ->assertHasNoErrors();

        expect($this->build->virusTotalLinks()->pluck('url')->all())->toBe([$url]);
    });

    it('refuses more than 25 links', function (): void {
        ($this->openForm)($this->build->id)
            ->set('virusTotalLinks', array_fill(0, 26, ['url' => $this->scan, 'label' => '']))
            ->call('save')
            ->assertHasErrors(['virusTotalLinks' => 'At most 25 VirusTotal links are allowed.']);
    });

    it('hides a live build when its scans change', function (): void {
        ($this->openForm)($this->build->id)
            ->set('virusTotalLinks.0.url', 'https://www.virustotal.com/gui/file/'.str_repeat('a', 64))
            ->call('save')
            ->assertHasNoErrors();

        expect($this->build->refresh()->isHeld())->toBeTrue()
            ->and($this->version->fresh()->held_at)->not->toBeNull()
            ->and(VerificationResult::query()->sole())
            ->mod_version_build_id->toBe($this->build->id)
            ->status->toBe(VerificationStatus::Pending)
            ->trigger->toBe(VerificationTrigger::DetailsUpdated);
    });

    it('leaves a live build alone when only a label or query changes', function (): void {
        ($this->openForm)($this->build->id)
            ->set('virusTotalLinks.0.url', $this->scan.'?nocache=1')
            ->set('virusTotalLinks.0.label', 'Archive')
            ->call('save')
            ->assertHasNoErrors();

        expect($this->build->refresh()->isHeld())->toBeFalse()
            ->and($this->build->virusTotalLinks()->sole())
            ->url->toBe($this->scan.'?nocache=1')
            ->label->toBe('Archive')
            ->and(VerificationResult::query()->count())->toBe(0);
    });

    it('checks a failed build again after its links are fixed', function (): void {
        $this->build->updateQuietly(['held_at' => now()->subHour(), 'verification_status' => VerificationStatus::Failed]);
        $failed = VerificationResult::factory()->forBuild($this->build)->failed()->create();

        ($this->openForm)($this->build->id)
            ->set('virusTotalLinks.0.url', 'https://www.virustotal.com/gui/file/'.str_repeat('a', 64))
            ->call('save')
            ->assertHasNoErrors();

        expect($this->build->refresh())
            ->held_at->not->toBeNull()
            ->verification_status->toBeNull()
            ->and(VerificationResult::query()->whereKeyNot($failed->id)->sole()->status)->toBe(VerificationStatus::Pending);
    });

    it('does not promise a release when the scans of a failed build stay the same', function (): void {
        $this->build->updateQuietly(['held_at' => now()->subHour(), 'verification_status' => VerificationStatus::Failed]);
        VerificationResult::factory()->forBuild($this->build)->failed()->create();

        ($this->openForm)($this->build->id)
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? '') === 'Your changes to this build are saved.');
    });
});
