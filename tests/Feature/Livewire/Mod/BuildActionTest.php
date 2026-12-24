<?php

declare(strict_types=1);

use App\Enums\TrackingEventType;
use App\Enums\VerificationTrigger;
use App\Jobs\PostModerationActionToDiscord;
use App\Models\Message;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\PublishingBlock;
use App\Models\SptVersion;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Models\VerificationResult;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

/**
 * @return array<string, mixed>
 */
function buildActionParams(ModVersionBuild $build): array
{
    $build->loadMissing('modVersion');

    return [
        'buildId' => $build->id,
        'versionId' => $build->mod_version_id,
        'modId' => $build->modVersion->mod_id,
        'buildLabel' => $build->label(),
        'versionNumber' => $build->modVersion->version,
        'buildDisabled' => $build->disabled,
    ];
}

/**
 * A published version with a 4.0 build and a second, 3.11 build.
 *
 * @return array{0: ModVersion, 1: ModVersionBuild, 2: ModVersionBuild}
 */
function versionWithTwoBuilds(?Mod $mod = null): array
{
    SptVersion::factory()->create(['version' => '4.0.1']);
    SptVersion::factory()->create(['version' => '3.11.4']);

    $mod ??= Mod::factory()->create(['published_at' => now()->subDay()]);
    $version = ModVersion::factory()->create([
        'mod_id' => $mod->id,
        'published_at' => now()->subDay(),
        'spt_version_constraint' => '~4.0.0',
    ]);
    $first = $version->builds()->sole();
    $first->update(['spt_version_constraint' => '~4.0.0']);

    $second = ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => '~3.11.0']);

    return [$version->refresh(), $first->refresh(), $second->refresh()];
}

it('disables a build with a required reason and logs a moderation event', function (): void {
    Queue::fake();
    config(['discord-alerts.webhook_urls.moderation' => 'https://discord.example/webhook']);
    $moderator = User::factory()->moderator()->create();
    [, , $build] = versionWithTwoBuilds();

    $component = Livewire::actingAs($moderator)
        ->test('mod.build-action', buildActionParams($build))
        ->call('disable')
        ->assertHasErrors(['moderationReason' => 'required']);

    expect($build->fresh()->disabled)->toBeFalse();

    $component->set('moderationReason', 'Malware report')
        ->set('moderationUserMessage', 'This build is disabled while we check a report.')
        ->call('disable')
        ->assertHasNoErrors()
        ->assertDispatched('mod-builds-updated');

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::BUILD_DISABLE->value)->sole();

    expect($build->fresh()->disabled)->toBeTrue()
        ->and($event->is_moderation_action)->toBeTrue()
        ->and($event->reason)->toBe('Malware report')
        ->and($event->visitable_id)->toBe($build->id);

    Queue::assertPushed(PostModerationActionToDiscord::class);
});

it('enables a disabled build and logs the event', function (): void {
    $moderator = User::factory()->moderator()->create();
    [, , $build] = versionWithTwoBuilds();
    $build->update(['disabled' => true]);

    Livewire::actingAs($moderator)
        ->test('mod.build-action', buildActionParams($build->refresh()))
        ->set('moderationReason', 'Report dismissed')
        ->set('moderationUserMessage', 'Your build is back.')
        ->call('enable')
        ->assertHasNoErrors();

    expect($build->fresh()->disabled)->toBeFalse()
        ->and(TrackingEvent::query()->where('event_name', TrackingEventType::BUILD_ENABLE->value)->sole()->reason)->toBe('Report dismissed');
});

it("doesn't promise players a held build when it is enabled", function (): void {
    Queue::fake();
    $moderator = User::factory()->moderator()->create();
    [, , $build] = versionWithTwoBuilds();
    $build->update(['disabled' => true, 'held_at' => now()]);

    Livewire::actingAs($moderator)
        ->test('mod.build-action', buildActionParams($build->refresh()))
        ->set('moderationReason', 'Report dismissed')
        ->set('moderationUserMessage', 'Your build is back.')
        ->call('enable')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? '') === 'It goes public once it passes the file check.');
});

it('posts the user message to Moderator Chat', function (): void {
    $moderator = User::factory()->moderator()->create();
    [, , $build] = versionWithTwoBuilds();

    Livewire::actingAs($moderator)
        ->test('mod.build-action', buildActionParams($build))
        ->set('moderationReason', 'Malware report')
        ->set('moderationUserMessage', 'This build is disabled while we check a report.')
        ->call('disable');

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::BUILD_DISABLE->value)->sole();
    $message = Message::query()->where('tracking_event_id', $event->id)->sole();

    expect($message->content)->toContain('This build is disabled while we check a report.')
        ->and($message->content)->toContain($build->modVersion->mod->name);
});

it('hides a disabled build from players everywhere', function (): void {
    [$version, $first, $second] = versionWithTwoBuilds();
    $threeEleven = SptVersion::query()->where('version', '3.11.4')->sole();

    expect($version->sptVersions()->pluck('spt_versions.id')->all())->toContain($threeEleven->id)
        ->and($version->visibleBuilds()->pluck('id')->all())->toContain($second->id);

    $second->update(['disabled' => true]);

    expect($version->sptVersions()->pluck('spt_versions.id')->all())->not->toContain($threeEleven->id)
        ->and($version->visibleBuilds()->pluck('id')->all())->toBe([$first->id]);

    $this->get($second->downloadUrl())->assertForbidden();
    $this->get($first->downloadUrl())->assertRedirect($first->link);
});

it('hides the version once every build is disabled and restores it on enable', function (): void {
    [$version, $first, $second] = versionWithTwoBuilds();
    $visible = fn (): bool => ModVersion::query()->publiclyVisible()->whereKey($version->id)->exists();

    expect($visible())->toBeTrue();

    $first->update(['disabled' => true]);
    $second->update(['disabled' => true]);

    expect($visible())->toBeFalse();

    $moderator = User::factory()->moderator()->create();

    Livewire::actingAs($moderator)
        ->test('mod.build-action', buildActionParams($second->refresh()))
        ->set('moderationReason', 'Cleared')
        ->set('moderationUserMessage', 'Back online.')
        ->call('enable');

    expect($visible())->toBeTrue();
});

it('lets only owners and admins remove a build and hides Remove on the last build', function (): void {
    $owner = User::factory()->create();
    $mod = Mod::factory()->create(['owner_id' => $owner->id, 'published_at' => now()->subDay()]);
    [$version, $first, $second] = versionWithTwoBuilds($mod);

    Livewire::actingAs(User::factory()->create())
        ->test('mod.build-action', buildActionParams($second))
        ->call('remove')
        ->assertForbidden();

    Livewire::actingAs(User::factory()->moderator()->create())
        ->test('mod.build-action', buildActionParams($second))
        ->call('remove')
        ->assertForbidden();

    expect($second->fresh())->not->toBeNull();

    Livewire::actingAs($owner)
        ->test('mod.build-action', buildActionParams($second))
        ->call('remove')
        ->assertHasNoErrors()
        ->assertDispatched('mod-builds-updated');

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::BUILD_DELETE->value)->sole();

    expect($second->fresh())->toBeNull()
        ->and($event->is_moderation_action)->toBeFalse();

    $admin = User::factory()->admin()->create();
    $lastBuild = Livewire::actingAs($admin)->test('mod.build-action', buildActionParams($first));

    expect($lastBuild->instance()->permissions['delete'])->toBeFalse();

    $lastBuild->call('remove')->assertForbidden();
    expect($version->builds()->count())->toBe(1);
});

it("requires a reason when an admin removes a build from someone else's mod", function (): void {
    [, , $build] = versionWithTwoBuilds();

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('mod.build-action', buildActionParams($build))
        ->call('remove')
        ->assertHasErrors(['moderationReason' => 'required']);

    expect($build->fresh())->not->toBeNull();
});

it('shows build events on the mod moderation history', function (): void {
    $moderator = User::factory()->moderator()->create();
    $owner = User::factory()->create(['name' => 'BuildOwner']);
    $mod = Mod::factory()->create(['owner_id' => $owner->id, 'published_at' => now()->subDay()]);
    [$version, $first, $second] = versionWithTwoBuilds($mod);
    $first->sptVersions()->sync([SptVersion::query()->where('version', '4.0.1')->sole()->id]);
    $second->sptVersions()->sync([SptVersion::query()->where('version', '3.11.4')->sole()->id]);

    foreach ([$first, $second] as $build) {
        TrackingEvent::factory()->moderationAction()->create([
            'event_name' => TrackingEventType::BUILD_DISABLE->value,
            'visitor_id' => $moderator->id,
            'visitable_type' => $build->getMorphClass(),
            'visitable_id' => $build->id,
        ]);
    }

    $other = ModVersionBuild::factory()->create();
    TrackingEvent::factory()->moderationAction()->create([
        'event_name' => TrackingEventType::BUILD_DISABLE->value,
        'visitor_id' => $moderator->id,
        'visitable_type' => $other->getMorphClass(),
        'visitable_id' => $other->id,
    ]);

    $this->actingAs($moderator);

    $history = Livewire::test('pages::admin.moderation-history', ['type' => 'mod', 'id' => $mod->id])
        ->assertSee('v'.$version->version.' (SPT 4.0.1)')
        ->assertSee('v'.$version->version.' (SPT 3.11.4)')
        ->assertSee('BuildOwner')
        ->assertSee('Disabled mod build');

    expect($history->instance()->actions->total())->toBe(2);
});

it('lets a blocked owner remove a build from their hidden mod', function (): void {
    $owner = User::factory()->create();
    [$version, , $second] = versionWithTwoBuilds(Mod::factory()->create(['owner_id' => $owner->id, 'published_at' => now()->subDay()]));
    // With one build left for visitors, only the owner's rights bring up the builds table.
    $second->update(['disabled' => true]);
    PublishingBlock::factory()->for($owner)->create();
    Mod::query()->whereKey($version->mod_id)->update(['published_at' => null]);
    $modal = 'mod-build-action-remove-'.$second->id;

    Livewire::withoutLazyLoading()
        ->actingAs($owner)
        ->test('mod.show.versions-tab', ['modId' => $version->mod_id])
        ->assertSeeHtml(sprintf('data-modal="%s"', $modal));

    $menu = Livewire::actingAs($owner)
        ->test('mod.build-action', buildActionParams($second->fresh()))
        ->call('loadMenu')
        ->assertSeeHtml(sprintf("name: '%s'", $modal))
        ->assertDontSee('Edit Build')
        ->assertDontSeeHtml(sprintf("name: 'mod-build-action-enable-%d'", $second->id));

    $menu->call('remove')->assertHasNoErrors();

    expect(ModVersionBuild::query()->find($second->id))->toBeNull();
});

it('shows another signed-in member no build menu', function (): void {
    [$version] = versionWithTwoBuilds();

    Livewire::withoutLazyLoading()
        ->actingAs(User::factory()->create())
        ->test('mod.show.versions-tab', ['modId' => $version->mod_id])
        ->assertSee('Released')
        ->assertDontSeeHtml('mod-build-action-remove-');
});

it('gives a blocked owner no build menu on a single-build version', function (): void {
    $owner = User::factory()->create();
    $mod = Mod::factory()->create(['owner_id' => $owner->id]);
    $version = ModVersion::factory()->for($mod)->create(['published_at' => now()->subDay(), 'spt_version_constraint' => '~4.0.0']);
    PublishingBlock::factory()->for($owner)->create();
    Mod::query()->whereKey($mod->id)->update(['published_at' => null]);

    Livewire::withoutLazyLoading()
        ->actingAs($owner)
        ->test('mod.show.versions-tab', ['modId' => $mod->id])
        ->assertSeeHtml(sprintf('data-modal="mod-version-action-delete-%d"', $version->id))
        ->assertDontSeeHtml('mod-build-action-remove-');
});

it('refuses to remove a build while it is checked', function (): void {
    $owner = User::factory()->create();
    [, , $build] = versionWithTwoBuilds(Mod::factory()->create(['owner_id' => $owner->id, 'published_at' => now()->subDay()]));
    $modal = 'mod-build-action-remove-'.$build->id;

    $component = Livewire::actingAs($owner)
        ->test('mod.build-action', buildActionParams($build))
        ->call('loadMenu')
        ->assertSee('Edit Build')
        ->assertSeeHtml(sprintf("name: '%s'", $modal));

    VerificationResult::factory()->forBuild($build)->create(['trigger' => VerificationTrigger::Upload]);

    $component->call('remove')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? '') === 'Being checked, try again in a moment.')
        ->assertNotDispatched('mod-builds-updated')
        ->assertSet('menuOpen', false)
        ->call('loadMenu')
        ->assertSee('Being checked, try again in a moment.')
        ->assertDontSee('Edit Build')
        ->assertDontSeeHtml(sprintf("name: '%s'", $modal));

    expect($build->fresh())->not->toBeNull();
});

it('unlocks a loaded menu when the check ends', function (): void {
    $owner = User::factory()->create();
    [, , $build] = versionWithTwoBuilds(Mod::factory()->create(['owner_id' => $owner->id, 'published_at' => now()->subDay()]));
    $result = VerificationResult::factory()->forBuild($build)->create(['trigger' => VerificationTrigger::Upload]);

    $component = Livewire::actingAs($owner)
        ->test('mod.build-action', buildActionParams($build))
        ->call('loadMenu')
        ->assertSee('Being checked, try again in a moment.');

    $result->delete();

    $component->dispatch('mod-builds-updated')
        ->assertDontSee('Being checked, try again in a moment.')
        ->assertSee('Edit Build');
});

it('lets staff remove a build during a check', function (): void {
    [, , $build] = versionWithTwoBuilds();
    VerificationResult::factory()->forBuild($build)->create(['trigger' => VerificationTrigger::Upload]);

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('mod.build-action', buildActionParams($build))
        ->set('moderationReason', 'Malware report')
        ->set('moderationUserMessage', 'We removed this build.')
        ->call('remove')
        ->assertHasNoErrors();

    expect($build->fresh())->toBeNull();
});
