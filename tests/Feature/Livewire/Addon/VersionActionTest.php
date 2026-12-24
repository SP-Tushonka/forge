<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Enums\TrackingEventType;
use App\Enums\VerificationStatus;
use App\Enums\VerificationTrigger;
use App\Jobs\RunVerificationJob;
use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\PublishingBlock;
use App\Models\SptVersion;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Models\VerificationResult;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->withoutDefer();
});

describe('version deletion from addon detail page', function (): void {
    it('allows addon owners to delete an addon version', function (): void {
        $owner = User::factory()->create();
        $addon = Addon::factory()->create(['owner_id' => $owner->id]);
        $version = AddonVersion::factory()->create(['addon_id' => $addon->id]);

        Livewire::actingAs($owner)
            ->test('pages::addon.show', [
                'addonId' => $addon->id,
                'slug' => $addon->slug,
            ])
            ->call('deleteAddonVersion', $version);

        expect(AddonVersion::query()->find($version->id))->toBeNull();
    });

    it('allows administrators to delete an addon version', function (): void {
        $admin = User::factory()->admin()->create();
        $addon = Addon::factory()->create();
        $version = AddonVersion::factory()->create(['addon_id' => $addon->id]);

        Livewire::actingAs($admin)
            ->test('pages::addon.show', [
                'addonId' => $addon->id,
                'slug' => $addon->slug,
            ])
            ->call('deleteAddonVersion', $version, 'Broken download link', 'Please upload a working build.');

        expect(AddonVersion::query()->find($version->id))->toBeNull();
    });

    it('prevents addon authors from deleting an addon version', function (): void {
        $author = User::factory()->create();
        $addon = Addon::factory()->create();
        $addon->addCollaborator($author);

        $version = AddonVersion::factory()->create(['addon_id' => $addon->id]);

        Livewire::actingAs($author)
            ->test('pages::addon.show', [
                'addonId' => $addon->id,
                'slug' => $addon->slug,
            ])
            ->call('deleteAddonVersion', $version)
            ->assertForbidden();

        expect(AddonVersion::query()->find($version->id))->not->toBeNull();
    });

    it('prevents unauthorized users from deleting an addon version', function (): void {
        $user = User::factory()->create(['user_role_id' => null]);

        $sptVersion = SptVersion::factory()->create();

        $mod = Mod::factory()->create([
            'disabled' => false,
            'published_at' => now(),
        ]);

        // Create a mod version with SPT support (required for mod visibility).
        $modVersion = ModVersion::factory()->for($mod)->create([
            'disabled' => false,
            'published_at' => now(),
        ]);
        $modVersion->sptVersions()->sync($sptVersion);

        $addon = Addon::factory()
            ->for($mod, 'mod')
            ->hasVersions(1, [
                'published_at' => now(),
                'disabled' => false,
            ])
            ->create([
                'published_at' => now(),
                'disabled' => false,
            ]);
        $version = $addon->versions->first();

        Livewire::actingAs($user)
            ->test('pages::addon.show', [
                'addonId' => $addon->id,
                'slug' => $addon->slug,
            ])
            ->call('deleteAddonVersion', $version)
            ->assertForbidden();

        expect(AddonVersion::query()->find($version->id))->not->toBeNull();
    });

    it('prevents moderators from deleting an addon version', function (): void {
        $moderator = User::factory()->moderator()->create();
        $addon = Addon::factory()->create();
        $version = AddonVersion::factory()->create(['addon_id' => $addon->id]);

        Livewire::actingAs($moderator)
            ->test('pages::addon.show', [
                'addonId' => $addon->id,
                'slug' => $addon->slug,
            ])
            ->call('deleteAddonVersion', $version)
            ->assertForbidden();

        expect(AddonVersion::query()->find($version->id))->not->toBeNull();
    });
});

describe('submit verification', function (): void {
    /**
     * Build the mount parameters for the addon version action component.
     *
     * @return array<string, mixed>
     */
    function addonVersionActionParams(AddonVersion $version): array
    {
        return [
            'versionId' => $version->id,
            'addonId' => $version->addon_id,
            'versionNumber' => $version->version,
            'versionDisabled' => (bool) $version->disabled,
            'versionPublished' => (bool) $version->published_at,
        ];
    }

    it('shows the submit item to the addon owner', function (): void {
        $owner = User::factory()->create();
        $addon = Addon::factory()->create(['owner_id' => $owner->id]);
        $version = AddonVersion::factory()->recycle($addon)->create();

        Livewire::actingAs($owner)
            ->test('addon.version-action', addonVersionActionParams($version))
            ->call('loadMenu')
            ->assertSee('Submit for Verification');
    });

    it('shows a resubmit label when the version has a verification status', function (): void {
        $owner = User::factory()->create();
        $addon = Addon::factory()->create(['owner_id' => $owner->id]);
        $version = AddonVersion::factory()->recycle($addon)->create([
            'verification_status' => VerificationStatus::Passed,
        ]);

        Livewire::actingAs($owner)
            ->test('addon.version-action', addonVersionActionParams($version))
            ->call('loadMenu')
            ->assertSee('Resubmit Verification');
    });

    it('queues a manual verification for the addon owner and notifies status badges', function (): void {
        Queue::fake();
        $owner = User::factory()->create();
        $addon = Addon::factory()->create(['owner_id' => $owner->id]);
        $version = AddonVersion::factory()->recycle($addon)->create();

        Livewire::actingAs($owner)
            ->test('addon.version-action', addonVersionActionParams($version))
            ->call('submitVerification')
            ->assertDispatched('verification-submitted.addon-version-'.$version->id);

        Queue::assertPushed(RunVerificationJob::class);

        expect(VerificationResult::query()
            ->where('verifiable_type', AddonVersion::class)
            ->where('verifiable_id', $version->id)
            ->where('trigger', VerificationTrigger::Manual)
            ->exists())->toBeTrue();
    });

    it('forbids users who are not authors of the addon', function (): void {
        Queue::fake();
        $version = AddonVersion::factory()->create();

        Livewire::actingAs(User::factory()->create())
            ->test('addon.version-action', addonVersionActionParams($version))
            ->call('submitVerification')
            ->assertForbidden();

        expect(VerificationResult::query()->count())->toBe(0);
    });
});

describe('disable moderation', function (): void {
    it('treats staff on the team who are not the owner as moderating', function (): void {
        $moderator = User::factory()->moderator()->create();
        $addon = Addon::factory()->create();
        $addon->addCollaborator($moderator, CollaboratorPermission::applicableTo($addon));

        $version = AddonVersion::factory()->recycle($addon)->create(['disabled' => false]);

        $component = Livewire::actingAs($moderator)
            ->test('addon.version-action', addonVersionActionParams($version))
            ->call('disable')
            ->assertHasErrors(['moderationReason' => 'required']);

        expect($version->fresh()->disabled)->toBeFalse();

        $component->set('moderationReason', 'Malware report')
            ->set('moderationUserMessage', 'This version is disabled while we check a report.')
            ->call('disable')
            ->assertHasNoErrors();

        $event = TrackingEvent::query()->where('event_name', TrackingEventType::ADDON_VERSION_DISABLE->value)->sole();

        expect($version->fresh()->disabled)->toBeTrue()
            ->and($event->is_moderation_action)->toBeTrue()
            ->and($event->reason)->toBe('Malware report');
    });
});

describe('an owner blocked from addons', function (): void {
    it('still gets Delete, without Edit, on a version of their hidden addon', function (): void {
        $owner = User::factory()->create();
        $addon = Addon::factory()->create(['owner_id' => $owner->id]);
        $version = AddonVersion::factory()->create(['addon_id' => $addon->id]);
        PublishingBlock::factory()->for($owner)->addons()->create();
        Addon::query()->whereKey($addon->id)->update(['published_at' => null]);
        $modal = 'addon-version-action-delete-'.$version->id;

        $tab = Livewire::withoutLazyLoading()
            ->actingAs($owner)
            ->test('addon.show.versions-tab', ['addonId' => $addon->id])
            ->assertSeeHtml(sprintf('data-modal="%s"', $modal));

        Livewire::actingAs($owner)
            ->test('addon.version-action', [
                'versionId' => $version->id,
                'addonId' => $addon->id,
                'versionNumber' => $version->version,
                'versionDisabled' => false,
                'versionPublished' => true,
            ])
            ->call('loadMenu')
            ->assertSeeHtml(sprintf("name: '%s'", $modal))
            ->assertDontSee('Edit Version')
            ->assertDontSee('Unpublish Version')
            ->assertDontSee('Submit for Verification');

        $tab->call('deleteAddonVersion', $version->id)->assertHasNoErrors();

        expect(AddonVersion::query()->withoutGlobalScopes()->find($version->id))->toBeNull();
    });

    it('shows another signed-in member no menu', function (): void {
        $addon = Addon::factory()->create();
        AddonVersion::factory()->create(['addon_id' => $addon->id]);

        Livewire::withoutLazyLoading()
            ->actingAs(User::factory()->create())
            ->test('addon.show.versions-tab', ['addonId' => $addon->id])
            ->assertSee('Released')
            ->assertDontSeeHtml('addon-version-action-delete-');
    });
});

describe('a version being checked', function (): void {
    it("can't be deleted by the addon owner", function (): void {
        $owner = User::factory()->create();
        $addon = Addon::factory()->create(['owner_id' => $owner->id]);
        $version = AddonVersion::factory()->create(['addon_id' => $addon->id]);
        VerificationResult::factory()->forAddonVersion($version)->create(['trigger' => VerificationTrigger::Upload]);

        Livewire::actingAs($owner)
            ->test('addon.version-action', addonVersionActionParams($version))
            ->call('loadMenu')
            ->assertSee('Being checked, try again in a moment.')
            ->assertSee('Edit Version')
            ->assertDontSee('Delete Version');

        Livewire::actingAs($owner)
            ->test('pages::addon.show', ['addonId' => $addon->id, 'slug' => $addon->slug])
            ->call('deleteAddonVersion', $version)
            ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? '') === 'Being checked, try again in a moment.');

        expect($version->fresh())->not->toBeNull();
    });

    it('unlocks a loaded menu when the check ends', function (): void {
        $owner = User::factory()->withMfa()->create();
        $addon = Addon::factory()->create(['owner_id' => $owner->id]);
        $version = AddonVersion::factory()->for($addon)->create();
        $result = VerificationResult::factory()->forAddonVersion($version)->create(['trigger' => VerificationTrigger::Upload]);

        $component = Livewire::actingAs($owner)
            ->test('addon.version-action', addonVersionActionParams($version))
            ->call('loadMenu')
            ->assertSee('Being checked, try again in a moment.');

        $result->delete();

        $component->dispatch('mod-builds-updated')
            ->assertDontSee('Being checked, try again in a moment.')
            ->assertSee('Delete Version');
    });
});
