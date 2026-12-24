<?php

declare(strict_types=1);

use App\Enums\FikaCompatibility;
use App\Enums\VerificationStatus;
use App\Enums\VerificationTrigger;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\SptVersion;
use App\Models\User;
use App\Models\VerificationResult;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

describe('Mod Version Edit Form', function (): void {

    beforeEach(function (): void {
        // Disable honeypot for testing
        config()->set('honeypot.enabled', false);

        // Mock HTTP responses for download link validation
        Http::fake([
            'https://example.com/download.7z' => Http::response('', 200, [
                'content-type' => 'application/octet-stream',
                'content-length' => '1048576',
            ]),
            'https://example.com/download.zip' => Http::response('', 200, [
                'content-type' => 'application/octet-stream',
                'content-disposition' => 'attachment; filename="mod.7z"',
                'content-length' => '2097152',
            ]),
            '*' => Http::response('', 200, [
                'content-type' => 'application/octet-stream',
                'content-disposition' => 'attachment; filename="mod.7z"',
                'content-length' => '1048576',
            ]),
        ]);
    });

    describe('Form Validation', function (): void {
        it('requires all required fields to update a mod version', function (): void {
            $user = User::factory()->withMfa()->create();
            $this->actingAs($user);

            $mod = Mod::factory()->create(['owner_id' => $user->id]);
            $modVersion = ModVersion::factory()->create([
                'mod_id' => $mod->id,
            ]);

            Livewire::test('pages::mod-version.edit', ['mod' => $mod, 'modVersion' => $modVersion])
                ->set('version', '')
                ->set('description', '')
                ->call('save')
                ->assertHasErrors(['version', 'description']);
        });

        it('validates version format when editing', function (): void {
            $user = User::factory()->withMfa()->create();
            $this->actingAs($user);

            $mod = Mod::factory()->create(['owner_id' => $user->id]);
            $modVersion = ModVersion::factory()->create([
                'mod_id' => $mod->id,
            ]);

            Livewire::test('pages::mod-version.edit', ['mod' => $mod, 'modVersion' => $modVersion])
                ->set('version', 'invalid-version')
                ->set('description', 'Test description')
                ->call('save')
                ->assertHasErrors(['version']);
        });

        it('validates dependencies when editing a mod version', function (): void {
            // Create test user with MFA
            $user = User::factory()->withMfa()->create();
            $this->actingAs($user);

            // Create the mod and version
            $mod = Mod::factory()->create(['owner_id' => $user->id]);
            $modVersion = ModVersion::factory()->create([
                'mod_id' => $mod->id,
                'version' => '1.0.0',
            ]);

            // Create a dependency mod
            $dependencyMod = Mod::factory()->create(['name' => 'Test Dependency']);

            $component = Livewire::test('pages::mod-version.edit', ['mod' => $mod, 'modVersion' => $modVersion]);

            // Add a dependency
            $component->call('addDependency');

            // Set only the mod ID without a constraint
            $component->call('updateDependencyModId', 0, (string) $dependencyMod->id);

            // Try to save
            $component->call('save');

            // Should have validation error for missing constraint
            $component->assertHasErrors(['dependencies.0.constraint' => 'required']);
        });
    });

    describe('Dependency Management', function (): void {
        it('allows editing a mod version to update dependencies', function (): void {
            // Create test user with MFA
            $user = User::factory()->withMfa()->create();
            $this->actingAs($user);

            // Create the mod that will own the version
            $mod = Mod::factory()->create(['owner_id' => $user->id]);
            $modVersion = ModVersion::factory()->create([
                'mod_id' => $mod->id,
                'version' => '1.0.0',
            ]);

            // Create dependency mods with versions
            $dependencyMod1 = Mod::factory()->create();
            ModVersion::factory()->create([
                'mod_id' => $dependencyMod1->id,
                'version' => '1.0.0',
            ]);

            $dependencyMod2 = Mod::factory()->create();
            ModVersion::factory()->create([
                'mod_id' => $dependencyMod2->id,
                'version' => '2.0.0',
            ]);

            // Initially create one dependency
            $modVersion->dependencies()->create([
                'dependent_mod_id' => $dependencyMod1->id,
                'constraint' => '~1.0.0',
            ]);

            // Test editing mod version to update dependencies
            // Note: Edit component loads existing values in mount(), so we don't need to set all fields
            Livewire::test('pages::mod-version.edit', ['mod' => $mod, 'modVersion' => $modVersion])
                ->set('honeypotData.nameFieldName', 'name')
                ->set('honeypotData.validFromFieldName', 'valid_from')
                ->set('honeypotData.encryptedValidFrom', encrypt(now()->timestamp))
                ->set('dependencies', [
                    ['modId' => (string) $dependencyMod2->id, 'constraint' => '^2.0.0'],
                ])
                ->call('save')
                ->assertHasNoErrors()
                ->assertRedirect();

            // Refresh and verify dependencies were updated
            $modVersion->refresh();
            $modVersion->load('dependencies', 'dependenciesResolved');

            expect($modVersion->dependencies)->toHaveCount(1);

            $dependency = $modVersion->dependencies->first();
            expect($dependency->dependent_mod_id)->toBe($dependencyMod2->id)
                ->and($dependency->constraint)->toBe('^2.0.0');

            // Verify resolved dependencies were updated
            expect($modVersion->dependenciesResolved)->toHaveCount(1);
            expect($modVersion->dependenciesResolved->first()->mod_id)->toBe($dependencyMod2->id);
        });

        it('auto-populates version constraint with latest version when selecting a dependency mod', function (): void {
            $user = User::factory()->withMfa()->create();
            $this->actingAs($user);

            $mod = Mod::factory()->create(['owner_id' => $user->id]);
            $modVersion = ModVersion::factory()->create([
                'mod_id' => $mod->id,
                'version' => '1.0.0',
            ]);

            $dependencyMod = Mod::factory()->create(['name' => 'Dep Mod']);
            ModVersion::factory()->create([
                'mod_id' => $dependencyMod->id,
                'version' => '1.0.0',
                'published_at' => now()->subDays(2),
            ]);
            ModVersion::factory()->create([
                'mod_id' => $dependencyMod->id,
                'version' => '2.3.1',
                'published_at' => now()->subDay(),
            ]);

            $component = Livewire::test('pages::mod-version.edit', ['mod' => $mod, 'modVersion' => $modVersion]);

            $component->call('addDependency');
            $component->call('updateDependencyModId', 0, (string) $dependencyMod->id);

            expect($component->get('dependencies.0.constraint'))->toBe('~2.3.1');
        });

        it('does not overwrite existing constraint when selecting a dependency mod', function (): void {
            $user = User::factory()->withMfa()->create();
            $this->actingAs($user);

            $mod = Mod::factory()->create(['owner_id' => $user->id]);
            $modVersion = ModVersion::factory()->create([
                'mod_id' => $mod->id,
                'version' => '1.0.0',
            ]);

            $dependencyMod = Mod::factory()->create(['name' => 'Dep Mod']);
            ModVersion::factory()->create([
                'mod_id' => $dependencyMod->id,
                'version' => '1.0.0',
                'published_at' => now(),
            ]);

            $component = Livewire::test('pages::mod-version.edit', ['mod' => $mod, 'modVersion' => $modVersion]);

            $component->call('addDependency');

            // Set a constraint before selecting a mod
            $dependencies = $component->get('dependencies');
            $dependencies[0]['constraint'] = '^1.0.0';
            $component->set('dependencies', $dependencies);

            $component->call('updateDependencyModId', 0, (string) $dependencyMod->id);

            // Should keep the user's constraint, not overwrite it
            expect($component->get('dependencies.0.constraint'))->toBe('^1.0.0');
        });
    });

    describe('Version Details', function (): void {
        it('allows clearing the published_at date when editing a mod version', function (): void {
            $user = User::factory()->withMfa()->create();
            $this->actingAs($user);

            $mod = Mod::factory()->create(['owner_id' => $user->id]);
            $modVersion = ModVersion::factory()->create([
                'mod_id' => $mod->id,
                'published_at' => now(),
            ]);

            Livewire::test('pages::mod-version.edit', ['mod' => $mod, 'modVersion' => $modVersion])
                ->assertNotSet('publishedAtDate', null)
                ->set('publishedAtDate', '')
                ->set('publishedAtTime', '')
                ->call('save')
                ->assertHasNoErrors()
                ->assertRedirect();

            $modVersion->refresh();
            expect($modVersion->published_at)->toBeNull();
        });

        it('allows updating fika compatibility status when editing a mod version', function (): void {
            $user = User::factory()->withMfa()->create();
            $this->actingAs($user);

            $mod = Mod::factory()->create(['owner_id' => $user->id]);
            $modVersion = ModVersion::factory()->create([
                'mod_id' => $mod->id,
                'fika_compatibility' => FikaCompatibility::Incompatible,
            ]);

            Livewire::test('pages::mod-version.edit', ['mod' => $mod, 'modVersion' => $modVersion])
                ->assertSet('fikaCompatibilityStatus', 'incompatible')
                ->set('fikaCompatibilityStatus', 'compatible')
                ->call('save')
                ->assertHasNoErrors()
                ->assertRedirect();

            $modVersion->refresh();
            expect($modVersion->fika_compatibility->value)->toBe('compatible');
        });
    });

    describe('Build Fields', function (): void {
        it('no longer accepts link, range or VirusTotal on the edit page', function (): void {
            $user = User::factory()->withMfa()->create();
            $this->actingAs($user);

            $mod = Mod::factory()->create(['owner_id' => $user->id]);
            $modVersion = ModVersion::factory()->create(['mod_id' => $mod->id]);

            $component = Livewire::test('pages::mod-version.edit', ['mod' => $mod, 'modVersion' => $modVersion]);

            foreach (['link', 'sptVersionConstraint', 'virusTotalLinks', 'matchingSptVersions', 'newModGuid'] as $property) {
                expect($component->instance())->not->toHaveProperty($property);
            }

            $component->assertDontSee('Download Link');
        });

        it('lists the builds in a note', function (): void {
            $user = User::factory()->withMfa()->create();
            $this->actingAs($user);

            SptVersion::factory()->create(['version' => '4.0.0']);
            SptVersion::factory()->create(['version' => '5.0.0']);

            $mod = Mod::factory()->create(['owner_id' => $user->id]);
            $modVersion = ModVersion::factory()->create(['mod_id' => $mod->id, 'spt_version_constraint' => '~4.0.0']);
            ModVersionBuild::factory()->for($modVersion, 'modVersion')->create(['spt_version_constraint' => '~5.0.0']);

            Livewire::test('pages::mod-version.edit', ['mod' => $mod, 'modVersion' => $modVersion])
                ->assertSee('This version has 2 builds')
                ->assertSeeHtml($mod->detail_url.'#versions');
        });
    });

    describe('Duplicate Version Numbers', function (): void {
        it('refuses renaming a version to a number the mod already has', function (): void {
            $user = User::factory()->withMfa()->create();
            $this->actingAs($user);

            $mod = Mod::factory()->create(['owner_id' => $user->id]);
            ModVersion::factory()->create(['mod_id' => $mod->id, 'version' => '1.0.0']);
            $modVersion = ModVersion::factory()->create(['mod_id' => $mod->id, 'version' => '2.0.0']);

            $component = Livewire::test('pages::mod-version.edit', ['mod' => $mod, 'modVersion' => $modVersion])
                ->set('version', '1.0.0')
                ->call('save')
                ->assertHasErrors(['version']);

            expect($component->errors()->first('version'))->toBe('Version 1.0.0 already exists on this mod. To add a download for another SPT version, use "Add Build" on that version in the Versions tab.');

            $component
                ->set('version', '2.0.0')
                ->call('save')
                ->assertHasNoErrors(['version']);
        });

        it('refuses renaming a version to a "v" prefixed copy of a number the mod already has', function (): void {
            $user = User::factory()->withMfa()->create();
            $this->actingAs($user);

            $mod = Mod::factory()->create(['owner_id' => $user->id]);
            ModVersion::factory()->create(['mod_id' => $mod->id, 'version' => '1.0.0']);
            $modVersion = ModVersion::factory()->create(['mod_id' => $mod->id, 'version' => '2.0.0']);

            $component = Livewire::test('pages::mod-version.edit', ['mod' => $mod, 'modVersion' => $modVersion])
                ->set('version', 'v1.0.0')
                ->call('save')
                ->assertHasErrors(['version']);

            expect($component->errors()->first('version'))->toBe('Version 1.0.0 already exists on this mod. To add a download for another SPT version, use "Add Build" on that version in the Versions tab.')
                ->and($modVersion->fresh()->version)->toBe('2.0.0');
        });
    });

    describe('SPT Pins', function (): void {
        beforeEach(function (): void {
            $this->user = User::factory()->withMfa()->create();
            $this->actingAs($this->user);

            $this->sptV42 = SptVersion::factory()->scheduled()->create(['version' => '4.2.0']);
            $this->sptV50 = SptVersion::factory()->scheduled()->create(['version' => '5.0.0']);

            $this->mod = Mod::factory()->create(['owner_id' => $this->user->id]);
            $this->modVersion = ModVersion::factory()->create([
                'mod_id' => $this->mod->id,
                'spt_version_constraint' => '~4.2.0',
            ]);
        });

        it('keeps the existing pin set on edit', function (): void {
            $this->modVersion->sptVersions()->updateExistingPivot($this->sptV42->id, ['pinned_to_spt_publish' => true]);
            ModVersionBuild::factory()->for($this->modVersion, 'modVersion')->create(['spt_version_constraint' => '~5.0.0']);

            Livewire::test('pages::mod-version.edit', ['mod' => $this->mod, 'modVersion' => $this->modVersion])
                ->assertSet('pinToSptVersions', true)
                ->call('save')
                ->assertHasNoErrors();

            $pinned = $this->modVersion->sptVersions()->wherePivot('pinned_to_spt_publish', true)->pluck('spt_versions.id')->all();

            expect($pinned)->toBe([$this->sptV42->id])
                ->and($this->modVersion->sptVersions()->pluck('spt_versions.id')->all())->toContain($this->sptV50->id);
        });

        it('unpins every SPT version when the pin is unticked', function (): void {
            $this->modVersion->sptVersions()->updateExistingPivot($this->sptV42->id, ['pinned_to_spt_publish' => true]);

            Livewire::test('pages::mod-version.edit', ['mod' => $this->mod, 'modVersion' => $this->modVersion])
                ->set('pinToSptVersions', false)
                ->call('save')
                ->assertHasNoErrors();

            expect($this->modVersion->sptVersions()->wherePivot('pinned_to_spt_publish', true)->exists())->toBeFalse()
                ->and($this->modVersion->sptVersions()->pluck('spt_versions.id')->all())->toBe([$this->sptV42->id]);
        });

        it("drops a held version's SPT row when its pin is unticked", function (): void {
            $this->modVersion->sptVersions()->updateExistingPivot($this->sptV42->id, ['pinned_to_spt_publish' => true]);
            $this->modVersion->builds()->sole()->update(['held_at' => now()]);

            expect($this->modVersion->sptVersions()->pluck('spt_versions.id')->all())->toBe([$this->sptV42->id]);

            Livewire::test('pages::mod-version.edit', ['mod' => $this->mod, 'modVersion' => $this->modVersion->fresh()])
                ->set('pinToSptVersions', false)
                ->call('save')
                ->assertHasNoErrors();

            expect($this->modVersion->sptVersions()->exists())->toBeFalse();
        });

        it('pins the unpublished SPT versions of the enabled builds when ticked with no pin set', function (): void {
            ModVersionBuild::factory()->for($this->modVersion, 'modVersion')->disabled()->create(['spt_version_constraint' => '~5.0.0']);

            Livewire::test('pages::mod-version.edit', ['mod' => $this->mod, 'modVersion' => $this->modVersion])
                ->set('pinToSptVersions', true)
                ->call('save')
                ->assertHasNoErrors();

            expect($this->modVersion->sptVersions()->wherePivot('pinned_to_spt_publish', true)->pluck('spt_versions.id')->all())
                ->toBe([$this->sptV42->id]);
        });
    });

    describe('File checks', function (): void {
        beforeEach(function (): void {
            $this->user = User::factory()->withMfa()->create();
            $this->actingAs($this->user);

            SptVersion::factory()->create(['version' => '4.0.0']);
            $this->mod = Mod::factory()->create(['owner_id' => $this->user->id, 'guid' => 'com.test.mod']);
            $this->modVersion = ModVersion::factory()->create([
                'mod_id' => $this->mod->id,
                'version' => '1.0.0',
                'spt_version_constraint' => '~4.0.0',
            ]);
        });

        it('keeps the changelog editable but refuses a new version number', function (): void {
            VerificationResult::factory()
                ->forBuild($this->modVersion->builds()->sole())
                ->create(['trigger' => VerificationTrigger::Upload]);

            Livewire::test('pages::mod-version.edit', ['mod' => $this->mod, 'modVersion' => $this->modVersion])
                ->assertSee('Being checked, try again in a moment.')
                ->set('description', 'Fixed a typo in the changelog.')
                ->call('save')
                ->assertHasNoErrors();

            Livewire::test('pages::mod-version.edit', ['mod' => $this->mod, 'modVersion' => $this->modVersion->fresh()])
                ->set('version', '1.0.1')
                ->call('save')
                ->assertHasErrors(['version' => 'Being checked, try again in a moment.'])
                ->assertNoRedirect();

            expect($this->modVersion->refresh())
                ->description->toBe('Fixed a typo in the changelog.')
                ->version->toBe('1.0.0');
        });

        it('keeps a number typed before the check editable, so it can be put back', function (): void {
            $disabled = function (Testable $component): int {
                preg_match('/<input[^>]*wire:model\.blur="version"[^>]*>/', $component->html(), $input);

                return preg_match('/\sdisabled[\s=>]/', $input[0]);
            };

            $component = Livewire::test('pages::mod-version.edit', ['mod' => $this->mod, 'modVersion' => $this->modVersion])
                ->set('version', '1.0.1')
                ->set('description', 'Fixed a typo in the changelog.');

            VerificationResult::factory()
                ->forBuild($this->modVersion->builds()->sole())
                ->create(['trigger' => VerificationTrigger::Upload]);

            $component->call('save')->assertHasErrors(['version' => 'Being checked, try again in a moment.']);

            expect($disabled($component))->toBe(0);

            $component->set('version', '1.0.0');

            expect($disabled($component))->toBe(1);

            $component->call('save')->assertHasNoErrors();

            expect($this->modVersion->refresh())
                ->description->toBe('Fixed a typo in the changelog.')
                ->version->toBe('1.0.0');
        });

        it("doesn't promise a release when only the changelog changed", function (): void {
            $this->modVersion->builds()->sole()->updateQuietly([
                'held_at' => now(),
                'verification_status' => VerificationStatus::Failed,
            ]);

            Livewire::test('pages::mod-version.edit', ['mod' => $this->mod, 'modVersion' => $this->modVersion])
                ->set('description', 'Fixed a typo in the changelog.')
                ->call('save')
                ->assertHasNoErrors()
                ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? '') === 'Mod version has been successfully updated.');
        });

        it('says a new version number goes public once it passes', function (): void {
            Queue::fake();
            config()->set('verification.auto_enabled', true);

            Livewire::test('pages::mod-version.edit', ['mod' => $this->mod, 'modVersion' => $this->modVersion])
                ->set('version', '1.0.1')
                ->call('save')
                ->assertHasNoErrors()
                ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? '') === 'It goes public once it passes the file check.');
        });
    });
});
