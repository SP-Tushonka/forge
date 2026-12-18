<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Enums\TrackingEventType;
use App\Models\Mod;
use App\Models\ModVersion;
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
