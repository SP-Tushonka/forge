<?php

declare(strict_types=1);

use App\Enums\ReportStatus;
use App\Enums\TrackingEventType;
use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\Collaborator;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\SptVersion;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Models\UserWarning;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function (): void {
    Notification::fake();
    $this->withoutDefer();

    $this->mod = Mod::factory()->create(['disabled' => false]);
    $this->owner = $this->mod->owner;
    $this->maintainer = User::factory()->create();
    Collaborator::factory()->for($this->mod, 'authorable')->for($this->maintainer, 'user')->create();

    $this->actionAs = fn (User $user, ?Mod $mod = null) => Livewire::actingAs($user)->test('mod.action', [
        'modId' => ($mod ?? $this->mod)->id,
        'modName' => ($mod ?? $this->mod)->name,
        'modFeatured' => false,
        'modDisabled' => false,
        'modPublished' => (bool) ($mod ?? $this->mod)->published_at,
    ]);
});

it('warns the picked maintainer on a staff disable and links both events to the report', function (): void {
    $report = pendingReportOn($this->mod);

    ($this->actionAs)(User::factory()->admin()->create())
        ->set('moderationReason', 'Malware')
        ->set('moderationUserMessage', 'Your mod was disabled')
        ->set('moderationReportId', $report->id)
        ->set('moderationResolveReport', true)
        ->set('moderationWarn', true)
        ->set('moderationWarnUserId', $this->maintainer->id)
        ->call('disable')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['heading'] ?? null) === 'User Warned')
        ->assertSet('moderationWarn', false)
        ->assertSet('moderationWarnUserId', null);

    $warning = UserWarning::query()->where('user_id', $this->maintainer->id)->sole();
    $events = $report->actions()->with('trackingEvent')->get()->map(fn ($action): string => $action->trackingEvent->event_name)->all();

    expect($this->mod->fresh()->disabled)->toBeTrue()
        ->and($warning->reason)->toBe('Malware')
        ->and($warning->user_message)->toBe('Your mod was disabled')
        ->and($events)->toEqualCanonicalizing([TrackingEventType::MOD_DISABLE->value, TrackingEventType::USER_WARN->value])
        ->and($report->fresh()->status)->toBe(ReportStatus::RESOLVED);
});

it('bans the warned user at the escalation step', function (): void {
    UserWarning::factory()->create(['user_id' => $this->maintainer->id]);

    ($this->actionAs)(User::factory()->admin()->create())
        ->set('moderationReason', 'Malware')
        ->set('moderationUserMessage', 'Your mod was disabled')
        ->set('moderationWarn', true)
        ->set('moderationWarnUserId', $this->maintainer->id)
        ->call('disable')
        ->assertHasNoErrors();

    expect($this->maintainer->fresh()->banInForce())->not->toBeNull();
});

it('requires a pick when Warn is ticked', function (): void {
    ($this->actionAs)(User::factory()->admin()->create())
        ->set('moderationReason', 'Malware')
        ->set('moderationUserMessage', 'Your mod was disabled')
        ->set('moderationWarn', true)
        ->call('disable')
        ->assertHasErrors(['moderationWarnUserId' => 'Pick who to warn.']);

    expect($this->mod->fresh()->disabled)->toBeFalse();
});

it('refuses a user outside the candidates before the action runs', function (): void {
    $stranger = User::factory()->create();

    ($this->actionAs)(User::factory()->admin()->create())
        ->set('moderationReason', 'Malware')
        ->set('moderationUserMessage', 'Your mod was disabled')
        ->set('moderationWarn', true)
        ->set('moderationWarnUserId', $stranger->id)
        ->call('disable')
        ->assertHasErrors(['moderationWarnUserId' => "This user can't be warned."])
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? '') === "This user can't be warned.");

    expect($this->mod->fresh()->disabled)->toBeFalse()
        ->and(UserWarning::query()->count())->toBe(0);
});

it('forbids the owner from disabling with a forged warning', function (): void {
    ($this->actionAs)($this->owner)
        ->set('moderationWarn', true)
        ->set('moderationWarnUserId', $this->maintainer->id)
        ->call('disable')
        ->assertForbidden();

    expect($this->mod->fresh()->disabled)->toBeFalse()
        ->and(UserWarning::query()->count())->toBe(0);
});

it('keeps the action and toasts when the warning is refused after it', function (): void {
    $maintainer = $this->maintainer;
    Mod::updated(fn () => $maintainer->ban());

    ($this->actionAs)(User::factory()->admin()->create())
        ->set('moderationReason', 'Malware')
        ->set('moderationUserMessage', 'Your mod was disabled')
        ->set('moderationWarn', true)
        ->set('moderationWarnUserId', $maintainer->id)
        ->call('disable')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === "The action went through, but the warning wasn't issued: {$maintainer->name} can no longer be warned.");

    expect($this->mod->fresh()->disabled)->toBeTrue()
        ->and(UserWarning::query()->count())->toBe(0);
});

it('offers the checkbox to staff only', function (): void {
    foreach ([$this->owner, $this->maintainer] as $user) {
        ($this->actionAs)($user)->call('loadMenu')->assertDontSee('Warn a team member');
    }

    ($this->actionAs)(User::factory()->admin()->create())->call('loadMenu')->assertSee('Warn a team member');
});

it('names the only candidate instead of a dropdown', function (): void {
    $mod = Mod::factory()->create(['disabled' => false]);

    ($this->actionAs)(User::factory()->admin()->create(), $mod)
        ->call('loadMenu')
        ->assertSee('Warn '.$mod->owner->name)
        ->assertDontSee('Who to warn');
});

it('shows the profile notice for each warnable candidate', function (): void {
    UserWarning::factory()->create(['user_id' => $this->maintainer->id]);

    ($this->actionAs)(User::factory()->admin()->create())
        ->call('loadMenu')
        ->assertSee('This will be their 2nd active warning. Confirming bans them for 7 days, until '.now()->addWeek()->format('F j, Y'));
});

it('greys out candidates the moderator may not warn', function (): void {
    $moderatorMaintainer = User::factory()->moderator()->create();
    Collaborator::factory()->for($this->mod, 'authorable')->for($moderatorMaintainer, 'user')->create();

    ($this->actionAs)(User::factory()->moderator()->create())
        ->call('loadMenu')
        ->assertSee($moderatorMaintainer->name." (can't be warned)");
});

it('warns on an addon disable', function (): void {
    $addon = Addon::factory()->create(['disabled' => false]);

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
        ->set('moderationWarn', true)
        ->set('moderationWarnUserId', $addon->owner->id)
        ->call('disable')
        ->assertHasNoErrors();

    expect(UserWarning::query()->where('user_id', $addon->owner->id)->count())->toBe(1);
});

it('warns on a mod version disable', function (): void {
    $version = ModVersion::factory()->create(['disabled' => false]);
    $owner = $version->mod->owner;

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('mod.version-action', [
            'versionId' => $version->id,
            'modId' => $version->mod->id,
            'versionNumber' => $version->version,
            'versionDisabled' => false,
            'versionPublished' => (bool) $version->published_at,
        ])
        ->set('moderationReason', 'Outdated')
        ->set('moderationUserMessage', 'Your version was disabled')
        ->set('moderationWarn', true)
        ->set('moderationWarnUserId', $owner->id)
        ->call('disable')
        ->assertHasNoErrors();

    expect(UserWarning::query()->where('user_id', $owner->id)->count())->toBe(1);
});

it('warns on an addon version disable', function (): void {
    $version = AddonVersion::factory()->create(['disabled' => false]);
    $owner = $version->addon->owner;

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('addon.version-action', [
            'versionId' => $version->id,
            'addonId' => $version->addon->id,
            'versionNumber' => $version->version,
            'versionDisabled' => false,
            'versionPublished' => (bool) $version->published_at,
        ])
        ->set('moderationReason', 'Outdated')
        ->set('moderationUserMessage', 'Your version was disabled')
        ->set('moderationWarn', true)
        ->set('moderationWarnUserId', $owner->id)
        ->call('disable')
        ->assertHasNoErrors();

    expect(UserWarning::query()->where('user_id', $owner->id)->count())->toBe(1);
});

it('does not warn again when another moderator already disabled the item', function (string $component, Closure $setUp): void {
    [$item, $owner, $props] = $setUp();

    $menu = Livewire::actingAs(User::factory()->admin()->create())
        ->test($component, $props)
        ->set('moderationReason', 'Malware')
        ->set('moderationUserMessage', 'Your content was disabled')
        ->set('moderationWarn', true)
        ->set('moderationWarnUserId', $owner->id);
    $item->updateQuietly(['disabled' => true]);

    $menu->call('disable')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'This was already disabled, so nothing was changed.');

    expect(UserWarning::query()->count())->toBe(0)
        ->and(TrackingEvent::query()->where('is_moderation_action', true)->count())->toBe(0);
})->with([
    'mod' => ['mod.action', function (): array {
        $mod = Mod::factory()->create(['disabled' => false]);

        return [$mod, $mod->owner, ['modId' => $mod->id, 'modName' => $mod->name, 'modFeatured' => false, 'modDisabled' => false, 'modPublished' => true]];
    }],
    'addon' => ['addon.action', function (): array {
        $addon = Addon::factory()->create(['disabled' => false]);

        return [$addon, $addon->owner, ['addonId' => $addon->id, 'addonName' => $addon->name, 'addonDisabled' => false, 'addonPublished' => true, 'addonDetached' => false]];
    }],
    'mod version' => ['mod.version-action', function (): array {
        $version = ModVersion::factory()->create(['disabled' => false]);

        return [$version, $version->mod->owner, ['versionId' => $version->id, 'modId' => $version->mod->id, 'versionNumber' => $version->version, 'versionDisabled' => false, 'versionPublished' => true]];
    }],
    'addon version' => ['addon.version-action', function (): array {
        $version = AddonVersion::factory()->create(['disabled' => false]);

        return [$version, $version->addon->owner, ['versionId' => $version->id, 'addonId' => $version->addon->id, 'versionNumber' => $version->version, 'versionDisabled' => false, 'versionPublished' => true]];
    }],
]);

it('warns on a build remove', function (): void {
    [$build, $owner] = warnableBuild(false);

    buildActionAs($build, User::factory()->admin()->create())
        ->set('moderationReason', 'Malware')
        ->set('moderationUserMessage', 'Your build was removed')
        ->set('moderationWarn', true)
        ->set('moderationWarnUserId', $owner->id)
        ->call('remove')
        ->assertHasNoErrors();

    expect(UserWarning::query()->where('user_id', $owner->id)->count())->toBe(1);
});

it('issues no warning from Enable', function (): void {
    [$build, $owner] = warnableBuild(true);

    buildActionAs($build, User::factory()->admin()->create())
        ->set('moderationReason', 'Fixed')
        ->set('moderationUserMessage', 'Your build is back')
        ->set('moderationWarn', true)
        ->set('moderationWarnUserId', $owner->id)
        ->call('enable')
        ->assertHasNoErrors();

    expect($build->fresh()->disabled)->toBeFalse()
        ->and(UserWarning::query()->count())->toBe(0);
});

it('warns on a parent-call delete', function (): void {
    $mod = Mod::factory()->create();
    $owner = $mod->owner;

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('pages::mod.index')
        ->call('deleteMod', $mod->id, 'mods', 'Malware', 'Removed', null, false, true, $owner->id)
        ->assertHasNoErrors();

    expect(Mod::query()->whereKey($mod->id)->exists())->toBeFalse()
        ->and(UserWarning::query()->where('user_id', $owner->id)->count())->toBe(1);
});

it('refuses a parent-call warning outside the candidates', function (): void {
    $mod = Mod::factory()->create();

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('pages::mod.index')
        ->call('deleteMod', $mod->id, 'mods', 'Malware', 'Removed', null, false, true, User::factory()->create()->id)
        ->assertHasErrors(['moderationWarnUserId']);

    expect(Mod::query()->whereKey($mod->id)->exists())->toBeTrue();
});

it('ignores a forged warning from the owner on a parent-call delete', function (): void {
    Livewire::actingAs($this->owner)
        ->test('pages::mod.index')
        ->call('deleteMod', $this->mod->id, 'mods', '', '', null, false, true, $this->maintainer->id)
        ->assertHasNoErrors();

    expect(Mod::query()->whereKey($this->mod->id)->exists())->toBeFalse()
        ->and(UserWarning::query()->count())->toBe(0);
});

function warnableBuild(bool $disabled): array
{
    SptVersion::factory()->create(['version' => '4.0.1']);
    $mod = Mod::factory()->create(['published_at' => now()->subDay()]);
    $version = ModVersion::factory()->create(['mod_id' => $mod->id, 'published_at' => now()->subDay(), 'spt_version_constraint' => '~4.0.0']);
    $build = ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => '~3.11.0', 'disabled' => $disabled]);

    return [$build, $mod->owner];
}

function buildActionAs(ModVersionBuild $build, User $user): Testable
{
    return Livewire::actingAs($user)->test('mod.build-action', [
        'buildId' => $build->id,
        'versionId' => $build->modVersion->id,
        'modId' => $build->modVersion->mod->id,
        'buildLabel' => $build->label(),
        'versionNumber' => $build->modVersion->version,
        'buildDisabled' => $build->disabled,
    ]);
}

it('issues no warning when the owner is staff acting on their own mod', function (): void {
    $admin = User::factory()->admin()->create();
    $mod = Mod::factory()->create(['owner_id' => $admin->id]);
    $maintainer = User::factory()->create();
    Collaborator::factory()->for($mod, 'authorable')->for($maintainer, 'user')->create();

    Livewire::actingAs($admin)
        ->test('pages::mod.index')
        ->call('deleteMod', $mod->id, 'mods', '', '', null, false, true, $maintainer->id);

    expect(Mod::query()->find($mod->id))->toBeNull()
        ->and(UserWarning::query()->count())->toBe(0);
});
