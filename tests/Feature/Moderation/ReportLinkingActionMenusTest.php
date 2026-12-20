<?php

declare(strict_types=1);

use App\Enums\ReportStatus;
use App\Enums\TrackingEventType;
use App\Models\Addon;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\ReportAction;
use App\Models\SptVersion;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->withoutDefer();
});

it('links a staff mod disable to the picked report and resolves it', function (): void {
    $mod = Mod::factory()->create(['disabled' => false]);
    $report = pendingReportOn($mod);

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('mod.action', [
            'modId' => $mod->id,
            'modName' => $mod->name,
            'modFeatured' => (bool) $mod->featured,
            'modDisabled' => false,
            'modPublished' => (bool) $mod->published_at,
        ])
        ->set('moderationReason', 'Malware')
        ->set('moderationUserMessage', 'Your mod was disabled')
        ->set('moderationReportId', $report->id)
        ->set('moderationResolveReport', true)
        ->call('disable')
        ->assertHasNoErrors()
        ->assertSet('moderationReportId', null)
        ->assertSet('moderationResolveReport', false);

    $action = $report->actions()->sole();

    expect($action->trackingEvent->event_name)->toBe(TrackingEventType::MOD_DISABLE->value)
        ->and($report->fresh()->status)->toBe(ReportStatus::RESOLVED)
        ->and($report->notes()->sole()->body)->toBe('Malware');
});

it('links without resolving when Resolve is unticked', function (): void {
    $addon = Addon::factory()->create(['disabled' => false]);
    $report = pendingReportOn($addon);

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('addon.action', [
            'addonId' => $addon->id,
            'addonName' => $addon->name,
            'addonDisabled' => false,
            'addonPublished' => (bool) $addon->published_at,
            'addonDetached' => false,
        ])
        ->set('moderationReason', 'Broken')
        ->set('moderationUserMessage', 'Your addon was disabled')
        ->set('moderationReportId', $report->id)
        ->call('disable')
        ->assertHasNoErrors();

    expect($report->actions()->count())->toBe(1)
        ->and($report->fresh()->status)->toBe(ReportStatus::PENDING);
});

it('runs the action without linking when Resolve is ticked but no report is picked', function (): void {
    $mod = Mod::factory()->create();
    $version = ModVersion::factory()->recycle($mod)->create(['disabled' => false, 'spt_version_constraint' => '>=4.0.0']);
    $report = pendingReportOn($mod);

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('mod.version-action', [
            'versionId' => $version->id,
            'modId' => $mod->id,
            'versionNumber' => $version->version,
            'versionDisabled' => false,
            'versionPublished' => (bool) $version->published_at,
        ])
        ->set('moderationReason', 'Outdated')
        ->set('moderationUserMessage', 'Your version was disabled')
        ->set('moderationResolveReport', true)
        ->call('disable')
        ->assertHasNoErrors();

    expect($version->fresh()->disabled)->toBeTrue()
        ->and(ReportAction::query()->count())->toBe(0)
        ->and($report->fresh()->status)->toBe(ReportStatus::PENDING);
});

it('blocks resolving without a reason on optional-reason modals', function (): void {
    $mod = Mod::factory()->create(['featured' => false]);
    $report = pendingReportOn($mod);

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('mod.action', [
            'modId' => $mod->id,
            'modName' => $mod->name,
            'modFeatured' => false,
            'modDisabled' => false,
            'modPublished' => (bool) $mod->published_at,
        ])
        ->set('moderationReportId', $report->id)
        ->set('moderationResolveReport', true)
        ->call('feature')
        ->assertHasErrors('moderationReason');

    expect($mod->fresh()->featured)->toBeFalse()
        ->and(ReportAction::query()->count())->toBe(0)
        ->and($report->fresh()->status)->toBe(ReportStatus::PENDING);
});

it('forbids an owner from posting a report id', function (): void {
    SptVersion::factory()->create(['version' => '4.0.1']);
    $owner = User::factory()->create();
    $mod = Mod::factory()->create(['owner_id' => $owner->id, 'published_at' => now()->subDay()]);
    $version = ModVersion::factory()->create(['mod_id' => $mod->id, 'published_at' => now()->subDay(), 'spt_version_constraint' => '~4.0.0']);
    $build = ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => '~3.11.0']);
    $report = pendingReportOn($mod);

    Livewire::actingAs($owner)
        ->test('mod.build-action', [
            'buildId' => $build->id,
            'versionId' => $version->id,
            'modId' => $mod->id,
            'buildLabel' => $build->label(),
            'versionNumber' => $version->version,
            'buildDisabled' => false,
        ])
        ->set('moderationReportId', $report->id)
        ->call('remove')
        ->assertForbidden();

    expect(ModVersionBuild::query()->whereKey($build->id)->exists())->toBeTrue()
        ->and(ReportAction::query()->count())->toBe(0);
});

it('links a parent-call delete', function (): void {
    $mod = Mod::factory()->create();
    $report = pendingReportOn($mod);

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('pages::mod.index')
        ->call('deleteMod', $mod->id, 'mods', 'Malware', 'Removed', $report->id, true)
        ->assertHasNoErrors();

    $action = $report->actions()->sole();

    expect($action->trackingEvent->event_name)->toBe(TrackingEventType::MOD_DELETE->value)
        ->and($report->fresh()->status)->toBe(ReportStatus::RESOLVED);
});
