<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Enums\TrackingEventType;
use App\Enums\VerificationTrigger;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\PublishingBlock;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Models\VerificationResult;
use Livewire\Livewire;

/**
 * Build the mount parameters for the version action component.
 *
 * @return array<string, mixed>
 */
function versionActionParams(ModVersion $version): array
{
    return [
        'versionId' => $version->id,
        'modId' => $version->mod_id,
        'versionNumber' => $version->version,
        'versionDisabled' => (bool) $version->disabled,
        'versionPublished' => (bool) $version->published_at,
    ];
}

describe('disable moderation', function (): void {
    it('treats staff on the team who are not the owner as moderating', function (): void {
        $moderator = User::factory()->moderator()->create();
        $mod = Mod::factory()->create();
        $mod->addCollaborator($moderator, CollaboratorPermission::applicableTo($mod));

        $version = ModVersion::factory()->recycle($mod)->create(['disabled' => false, 'spt_version_constraint' => '>=4.0.0']);

        $component = Livewire::actingAs($moderator)
            ->test('mod.version-action', versionActionParams($version))
            ->call('disable')
            ->assertHasErrors(['moderationReason' => 'required']);

        expect($version->fresh()->disabled)->toBeFalse();

        $component->set('moderationReason', 'Malware report')
            ->set('moderationUserMessage', 'This version is disabled while we check a report.')
            ->call('disable')
            ->assertHasNoErrors();

        $event = TrackingEvent::query()->where('event_name', TrackingEventType::VERSION_DISABLE->value)->sole();

        expect($version->fresh()->disabled)->toBeTrue()
            ->and($event->is_moderation_action)->toBeTrue()
            ->and($event->reason)->toBe('Malware report');
    });
});

describe('an owner blocked from mods', function (): void {
    it('still gets Delete, without Edit, on a version of their hidden mod', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        $version = ModVersion::factory()->recycle($mod)->create(['disabled' => false, 'spt_version_constraint' => '>=4.0.0']);
        PublishingBlock::factory()->for($owner)->create();
        Mod::query()->whereKey($mod->id)->update(['published_at' => null]);
        $modal = 'mod-version-action-delete-'.$version->id;

        $tab = Livewire::withoutLazyLoading()
            ->actingAs($owner)
            ->test('mod.show.versions-tab', ['modId' => $mod->id])
            ->assertSeeHtml(sprintf('data-modal="%s"', $modal));

        Livewire::actingAs($owner)
            ->test('mod.version-action', versionActionParams($version))
            ->call('loadMenu')
            ->assertSeeHtml(sprintf("name: '%s'", $modal))
            ->assertDontSee('Edit Version')
            ->assertDontSee('Unpublish Version');

        $tab->call('deleteModVersion', $version->id)->assertHasNoErrors();

        expect(ModVersion::query()->withoutGlobalScopes()->find($version->id))->toBeNull();
    });

    it('shows another signed-in member no menu', function (): void {
        // A guest-visible mod, or another member couldn't open the tab at all.
        $mod = visibleMod();

        Livewire::withoutLazyLoading()
            ->actingAs(User::factory()->create())
            ->test('mod.show.versions-tab', ['modId' => $mod->id])
            ->assertSee('Released')
            ->assertDontSeeHtml('mod-version-action-delete-');
    });
});

describe('a version being checked', function (): void {
    beforeEach(function (): void {
        $this->owner = User::factory()->create();
        $this->mod = Mod::factory()->create(['owner_id' => $this->owner->id, 'published_at' => now()->subDay()]);
        $this->version = ModVersion::factory()->recycle($this->mod)->create([
            'disabled' => false,
            'published_at' => now()->subDay(),
            'spt_version_constraint' => '>=4.0.0',
        ]);
        VerificationResult::factory()->forBuild($this->version->builds()->sole())->create(['trigger' => VerificationTrigger::Upload]);
    });

    it("can't be deleted by its owner", function (): void {
        Livewire::actingAs($this->owner)
            ->test('mod.version-action', versionActionParams($this->version))
            ->call('loadMenu')
            ->assertSee('Being checked, try again in a moment.')
            ->assertSee('Edit Version')
            ->assertDontSee('Delete Version');

        Livewire::withoutLazyLoading()
            ->actingAs($this->owner)
            ->test('mod.show.versions-tab', ['modId' => $this->mod->id])
            ->call('deleteModVersion', $this->version->id)
            ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? '') === 'Being checked, try again in a moment.');

        expect($this->version->fresh())->not->toBeNull();
    });

    it('unlocks a loaded menu when the check ends', function (): void {
        $component = Livewire::actingAs($this->owner)
            ->test('mod.version-action', versionActionParams($this->version))
            ->call('loadMenu')
            ->assertSee('Being checked, try again in a moment.');

        VerificationResult::query()->sole()->delete();

        $component->dispatch('mod-builds-updated')
            ->assertDontSee('Being checked, try again in a moment.')
            ->assertSee('Delete Version');
    });

    it('can still be deleted by staff', function (): void {
        Livewire::withoutLazyLoading()
            ->actingAs(User::factory()->admin()->create())
            ->test('mod.show.versions-tab', ['modId' => $this->mod->id])
            ->call('deleteModVersion', $this->version->id, 'Malware report', 'We removed this version.')
            ->assertHasNoErrors();

        expect(ModVersion::query()->withoutGlobalScopes()->find($this->version->id))->toBeNull();
    });
});
