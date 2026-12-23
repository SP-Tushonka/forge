<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Enums\TrackingEventType;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\PublishingBlock;
use App\Models\TrackingEvent;
use App\Models\User;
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
