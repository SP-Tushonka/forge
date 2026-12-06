<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\CollaboratorInvitation;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\SptVersion;
use App\Models\User;
use Livewire\Livewire;

/**
 * Create a publicly visible mod with a published version pinned to a known SPT version so the parent mod always
 * resolves to publicly visible. Without pinning the constraint the factory's random value can leave the mod hidden.
 *
 * @param  array<string, mixed>  $modAttributes
 */
function createVisibleModForAddonShow(array $modAttributes = [], ?User $owner = null): Mod
{
    $sptVersion = SptVersion::query()->firstOrCreate(
        ['version' => '3.9.0'],
        SptVersion::factory()->make(['version' => '3.9.0'])->toArray(),
    );

    $factory = Mod::factory();
    if ($owner instanceof User) {
        $factory = $factory->for($owner, 'owner');
    }

    $mod = $factory->create($modAttributes);

    $modVersion = ModVersion::factory()->create([
        'mod_id' => $mod->id,
        'published_at' => now()->subDay(),
        'spt_version_constraint' => '>=3.0.0',
    ]);
    $modVersion->sptVersions()->sync($sptVersion->id);

    return $mod;
}

describe('ribbon', function (): void {
    beforeEach(function (): void {
        $this->user = User::factory()->moderator()->create();
        $this->mod = Mod::factory()->create();
    });

    it('shows disabled ribbon when addon is disabled to moderator', function (): void {
        $moderator = User::factory()->moderator()->create();
        $addon = Addon::factory()
            ->for($this->mod)
            ->disabled()
            ->create();

        $response = $this->actingAs($moderator)
            ->get(route('addon.show', [$addon->id, $addon->slug]));

        $response->assertOk()
            ->assertSee('Disabled');
    });

    it('shows unpublished ribbon when addon is unpublished to moderator', function (): void {
        $moderator = User::factory()->moderator()->create();
        $addon = Addon::factory()
            ->for($this->mod)
            ->create(['published_at' => null]);

        $response = $this->actingAs($moderator)
            ->get(route('addon.show', [$addon->id, $addon->slug]));

        $response->assertOk()
            ->assertSee('Unpublished');
    });

    it('shows scheduled ribbon when addon is scheduled for future', function (): void {
        $addon = Addon::factory()
            ->for($this->mod)
            ->create(['published_at' => now()->addWeek()]);

        $response = $this->actingAs($this->user)
            ->get(route('addon.show', [$addon->id, $addon->slug]));

        $response->assertSeeLivewire('ribbon.addon')
            ->assertSee('Scheduled');
    });

    it('does not show ribbon when addon is published and enabled', function (): void {
        $addon = Addon::factory()
            ->for($this->mod)
            ->published()
            ->hasVersions(1, ['published_at' => now()])
            ->create();

        $response = $this->actingAs($this->user)
            ->get(route('addon.show', [$addon->id, $addon->slug]));

        $response->assertSeeLivewire('ribbon.addon')
            ->assertDontSee('ribbon red')
            ->assertDontSee('ribbon amber')
            ->assertDontSee('ribbon emerald');
    });

    it('gives the disabled ribbon priority over unpublished for moderator', function (): void {
        $moderator = User::factory()->moderator()->create();
        $addon = Addon::factory()
            ->for($this->mod)
            ->disabled()
            ->create(['published_at' => null]);

        $response = $this->actingAs($moderator)
            ->get(route('addon.show', [$addon->id, $addon->slug]));

        $response->assertOk()
            ->assertSee('Disabled')
            ->assertDontSee('Unpublished');
    });

    it('shows ribbon to addon owner even if unpublished', function (): void {
        $owner = User::factory()->create();
        $addon = Addon::factory()
            ->for($this->mod)
            ->for($owner, 'owner')
            ->create(['published_at' => null]);

        $response = $this->actingAs($owner)
            ->get(route('addon.show', [$addon->id, $addon->slug]));

        $response->assertSeeLivewire('ribbon.addon')
            ->assertSee('Unpublished');
    });

    it('shows ribbon to addon author even if unpublished', function (): void {
        $owner = User::factory()->create();
        $author = User::factory()->create();
        $addon = Addon::factory()
            ->for($this->mod)
            ->for($owner, 'owner')
            ->create(['published_at' => null]);

        $addon->addCollaborator($author);

        $response = $this->actingAs($author)
            ->get(route('addon.show', [$addon->id, $addon->slug]));

        $response->assertSeeLivewire('ribbon.addon')
            ->assertSee('Unpublished');
    });

    it('shows disabled ribbon to admin', function (): void {
        $admin = User::factory()->admin()->create();
        $addon = Addon::factory()
            ->for($this->mod)
            ->disabled()
            ->create();

        $response = $this->actingAs($admin)
            ->get(route('addon.show', [$addon->id, $addon->slug]));

        $response->assertOk()
            ->assertSee('Disabled');
    });
});

describe('warnings', function (): void {
    beforeEach(function (): void {
        SptVersion::factory()->create(['version' => '1.0.0']);
        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    });

    it('does not show no published versions warning when addon has a published version in the past', function (): void {
        $mod = Mod::factory()->create([
            'disabled' => false,
            'published_at' => now()->subDay(),
        ]);

        $addon = Addon::factory()
            ->for($mod)
            ->for($this->user, 'owner')
            ->create([
                'disabled' => false,
                'published_at' => null,
            ]);

        AddonVersion::factory()
            ->for($addon)
            ->create([
                'disabled' => false,
                'published_at' => now()->subHour(),
            ]);

        $component = Livewire::test('pages::addon.show', ['addonId' => $addon->id, 'slug' => $addon->slug]);

        $warnings = $component->instance()->getWarningMessages();

        expect($warnings)->not->toHaveKey('no_published_versions')
            ->and($warnings)->toHaveKey('unpublished');
    });

    it('shows no published versions warning when addon has a version scheduled for future', function (): void {
        $mod = Mod::factory()->create([
            'disabled' => false,
            'published_at' => now()->subDay(),
        ]);

        $addon = Addon::factory()
            ->for($mod)
            ->for($this->user, 'owner')
            ->create([
                'disabled' => false,
                'published_at' => now()->subDay(),
            ]);

        AddonVersion::factory()
            ->for($addon)
            ->create([
                'disabled' => false,
                'published_at' => now()->addDay(),
            ]);

        $component = Livewire::test('pages::addon.show', ['addonId' => $addon->id, 'slug' => $addon->slug]);

        $warnings = $component->instance()->getWarningMessages();

        expect($warnings)->toHaveKey('no_published_versions');
    });

    it('shows no published versions warning when addon has only unpublished versions', function (): void {
        $mod = Mod::factory()->create([
            'disabled' => false,
            'published_at' => now()->subDay(),
        ]);

        $addon = Addon::factory()
            ->for($mod)
            ->for($this->user, 'owner')
            ->create([
                'disabled' => false,
                'published_at' => now()->subDay(),
            ]);

        AddonVersion::factory()
            ->for($addon)
            ->create([
                'disabled' => false,
                'published_at' => null,
            ]);

        $component = Livewire::test('pages::addon.show', ['addonId' => $addon->id, 'slug' => $addon->slug]);

        $warnings = $component->instance()->getWarningMessages();

        expect($warnings)->toHaveKey('no_published_versions');
    });

    it('shows unpublished warning when addon is not published', function (): void {
        $mod = Mod::factory()->create([
            'disabled' => false,
            'published_at' => now()->subDay(),
        ]);

        $addon = Addon::factory()
            ->for($mod)
            ->for($this->user, 'owner')
            ->create([
                'disabled' => false,
                'published_at' => null,
            ]);

        AddonVersion::factory()
            ->for($addon)
            ->create([
                'disabled' => false,
                'published_at' => now()->subDay(),
            ]);

        $component = Livewire::test('pages::addon.show', ['addonId' => $addon->id, 'slug' => $addon->slug]);

        $warnings = $component->instance()->getWarningMessages();

        expect($warnings)->toHaveKey('unpublished');
    });

    it('does not show unpublished warning when addon is published', function (): void {
        $mod = Mod::factory()->create([
            'disabled' => false,
            'published_at' => now()->subDay(),
        ]);

        $addon = Addon::factory()
            ->for($mod)
            ->for($this->user, 'owner')
            ->create([
                'disabled' => false,
                'published_at' => now()->subDay(),
            ]);

        AddonVersion::factory()
            ->for($addon)
            ->create([
                'disabled' => false,
                'published_at' => now()->subDay(),
            ]);

        $component = Livewire::test('pages::addon.show', ['addonId' => $addon->id, 'slug' => $addon->slug]);

        $warnings = $component->instance()->getWarningMessages();

        expect($warnings)->not->toHaveKey('unpublished');
    });

    it('shows disabled warning when addon is disabled', function (): void {
        // The user must be a moderator to view disabled addons.
        $moderator = User::factory()->moderator()->create();
        $this->actingAs($moderator);

        $mod = Mod::factory()->create([
            'disabled' => false,
            'published_at' => now()->subDay(),
        ]);

        $addon = Addon::factory()
            ->for($mod)
            ->for($moderator, 'owner')
            ->create([
                'disabled' => true,
                'published_at' => now()->subDay(),
            ]);

        AddonVersion::factory()
            ->for($addon)
            ->create([
                'disabled' => false,
                'published_at' => now()->subDay(),
            ]);

        $component = Livewire::test('pages::addon.show', ['addonId' => $addon->id, 'slug' => $addon->slug]);

        $warnings = $component->instance()->getWarningMessages();

        expect($warnings)->toHaveKey('disabled');
    });

    it('shows no enabled versions warning when all versions are disabled', function (): void {
        $mod = Mod::factory()->create([
            'disabled' => false,
            'published_at' => now()->subDay(),
        ]);

        $addon = Addon::factory()
            ->for($mod)
            ->for($this->user, 'owner')
            ->create([
                'disabled' => false,
                'published_at' => now()->subDay(),
            ]);

        AddonVersion::factory()
            ->for($addon)
            ->create([
                'disabled' => true,
                'published_at' => now()->subDay(),
            ]);

        $component = Livewire::test('pages::addon.show', ['addonId' => $addon->id, 'slug' => $addon->slug]);

        $warnings = $component->instance()->getWarningMessages();

        expect($warnings)->toHaveKey('no_enabled_versions');
    });

    it('shows no versions warning when addon has no versions at all', function (): void {
        $mod = Mod::factory()->create([
            'disabled' => false,
            'published_at' => now()->subDay(),
        ]);

        $addon = Addon::factory()
            ->for($mod)
            ->for($this->user, 'owner')
            ->create([
                'disabled' => false,
                'published_at' => now()->subDay(),
            ]);

        $component = Livewire::test('pages::addon.show', ['addonId' => $addon->id, 'slug' => $addon->slug]);

        $warnings = $component->instance()->getWarningMessages();

        expect($warnings)->toHaveKey('no_versions');
    });

    it('does not show warnings to guests', function (): void {
        auth()->logout();

        $mod = Mod::factory()->create([
            'disabled' => false,
            'published_at' => now()->subDay(),
        ]);

        $addon = Addon::factory()
            ->for($mod)
            ->for(User::factory()->create(), 'owner')
            ->create([
                'disabled' => false,
                'published_at' => null,
            ]);

        AddonVersion::factory()
            ->for($addon)
            ->create([
                'disabled' => false,
                'published_at' => now()->subDay(),
            ]);

        // This fails authorization, so a 403 is expected.
        $this->get(route('addon.show', [$addon->id, $addon->slug]))
            ->assertForbidden();
    });

    it('shows warnings to addon owner', function (): void {
        $mod = Mod::factory()->create([
            'disabled' => false,
            'published_at' => now()->subDay(),
        ]);

        $addon = Addon::factory()
            ->for($mod)
            ->for($this->user, 'owner')
            ->create([
                'disabled' => false,
                'published_at' => null,
            ]);

        AddonVersion::factory()
            ->for($addon)
            ->create([
                'disabled' => false,
                'published_at' => now()->subDay(),
            ]);

        $component = Livewire::test('pages::addon.show', ['addonId' => $addon->id, 'slug' => $addon->slug]);

        expect($component->instance()->shouldShowWarnings())->toBeTrue()
            ->and($component->instance()->getWarningMessages())->toHaveKey('unpublished');
    });

    it('shows warnings to addon author', function (): void {
        $owner = User::factory()->create();

        $mod = Mod::factory()->create([
            'disabled' => false,
            'published_at' => now()->subDay(),
        ]);

        $addon = Addon::factory()
            ->for($mod)
            ->for($owner, 'owner')
            ->create([
                'disabled' => false,
                'published_at' => null,
            ]);
        $addon->addCollaborator($this->user);

        AddonVersion::factory()
            ->for($addon)
            ->create([
                'disabled' => false,
                'published_at' => now()->subDay(),
            ]);

        $component = Livewire::test('pages::addon.show', ['addonId' => $addon->id, 'slug' => $addon->slug]);

        expect($component->instance()->shouldShowWarnings())->toBeTrue()
            ->and($component->instance()->getWarningMessages())->toHaveKey('unpublished');
    });

    it('shows parent mod warning when parent mod has no published versions', function (): void {
        $mod = Mod::factory()->create([
            'disabled' => false,
            'published_at' => now()->subDay(),
        ]);

        $addon = Addon::factory()
            ->for($mod)
            ->for($this->user, 'owner')
            ->create([
                'disabled' => false,
                'published_at' => now()->subDay(),
            ]);

        AddonVersion::factory()
            ->for($addon)
            ->create([
                'disabled' => false,
                'published_at' => now()->subDay(),
            ]);

        $component = Livewire::test('pages::addon.show', ['addonId' => $addon->id, 'slug' => $addon->slug]);

        expect($component->instance()->shouldShowWarnings())->toBeTrue()
            ->and($component->instance()->getWarningMessages())->toHaveKey('parent_mod_not_visible');
    });
});

describe('rendering', function (): void {
    it('displays addon details on the show page', function (): void {
        $mod = createVisibleModForAddonShow(['name' => 'Parent Mod']);
        $addon = Addon::factory()->for($mod)->published()->withVersions(1)->create([
            'name' => 'Display Test Addon',
            'teaser' => 'This is a test teaser',
        ]);

        $this->get(route('addon.show', [$addon->id, $addon->slug]))
            ->assertOk()
            ->assertSee('Display Test Addon')
            ->assertSee('This is a test teaser')
            ->assertSee('Parent Mod');
    });

    it('renders the show page for a detached addon', function (): void {
        $mod = createVisibleModForAddonShow();
        $addon = Addon::factory()->for($mod)->published()->withVersions(1)->detached()->create([
            'name' => 'Detached Addon',
        ]);

        // The uppercase "DETACHED" badge is a CSS text-transform only verifiable in a browser; assert the addon name
        // renders for a guest instead. The staff-visible detached banner is covered in the Addon model hub.
        $this->get(route('addon.show', [$addon->id, $addon->slug]))
            ->assertOk()
            ->assertSee('Detached Addon');
    });

    it('lists accepted collaborators under "Collaborators" on the show page and never pending invitees', function (): void {
        $mod = createVisibleModForAddonShow();
        $addon = Addon::factory()->for($mod)->published()->withVersions(1)->create();
        $member = User::factory()->create(['name' => 'AcceptedMemberName']);
        $invitee = User::factory()->create(['name' => 'PendingInviteeName']);
        $addon->addCollaborator($member, [CollaboratorPermission::PinComments]);
        CollaboratorInvitation::factory()->for($addon, 'authorable')->for($invitee, 'user')->create();

        $this->get(route('addon.show', [$addon->id, $addon->slug]))
            ->assertOk()
            ->assertSee('Collaborators')
            ->assertSee('AcceptedMemberName')
            ->assertDontSee('PendingInviteeName')
            ->assertDontSee('Additional Authors');
    });

    it('lists maintainers and collaborators under their own headings', function (): void {
        $mod = createVisibleModForAddonShow();
        $addon = Addon::factory()->for($mod)->published()->withVersions(1)->create();
        $addon->addCollaborator(User::factory()->create(['name' => 'MaintainerMira']), [CollaboratorPermission::ManageVersions]);
        $addon->addCollaborator(User::factory()->create(['name' => 'CollaboratorLua']), [CollaboratorPermission::PinComments]);

        $this->get(route('addon.show', [$addon->id, $addon->slug]))
            ->assertOk()
            ->assertSeeInOrder(['data-test="maintainers"', 'MaintainerMira', 'data-test="collaborators"', 'CollaboratorLua'], false);
    });

    it('leaves out a heading with nobody under it', function (): void {
        $mod = createVisibleModForAddonShow();
        $addon = Addon::factory()->for($mod)->published()->withVersions(1)->create();
        $addon->addCollaborator(User::factory()->create(['name' => 'CollaboratorLua']), [CollaboratorPermission::PinComments]);

        $this->get(route('addon.show', [$addon->id, $addon->slug]))
            ->assertOk()
            ->assertSee('data-test="collaborators"', false)
            ->assertDontSee('data-test="maintainers"', false);
    });
});

describe('mod addons tab', function (): void {
    it('displays the addons tab count on the mod page', function (): void {
        $mod = createVisibleModForAddonShow();
        Addon::factory()->count(3)->for($mod)->published()->withVersions(1)->create();

        $this->get(route('mod.show', [$mod->id, $mod->slug]))
            ->assertOk()
            ->assertSeeInOrder(["selectedTab = 'addons'", '>3</span>'], false);
    });

    it('shows an empty state when the mod has no addons', function (): void {
        $mod = createVisibleModForAddonShow();

        $this->get(route('mod.show', [$mod->id, $mod->slug]))
            ->assertOk()
            ->assertSeeInOrder(["selectedTab = 'addons'", '>0</span>'], false);
    });

    it('hides the addons tab when addons are disabled for the mod', function (): void {
        $mod = createVisibleModForAddonShow(['addons_disabled' => true]);

        $this->get(route('mod.show', [$mod->id, $mod->slug]))
            ->assertOk()
            ->assertDontSee('Addons');
    });

    it('lets the mod owner create an addon from the empty state', function (): void {
        $user = User::factory()->withMfa()->create();
        $mod = createVisibleModForAddonShow(owner: $user);

        $this->actingAs($user)
            ->get(route('mod.show', [$mod->id, $mod->slug]))
            ->assertOk()
            ->assertSeeInOrder(["selectedTab = 'addons'", '>0</span>'], false)
            ->assertSee('Create Addon');
    });
});

describe('editing access', function (): void {
    it('prevents a non-owner from accessing the edit page', function (): void {
        $user = User::factory()->create();
        $mod = createVisibleModForAddonShow();
        $addon = Addon::factory()->for($mod)->create();

        $this->actingAs($user)
            ->get(route('addon.edit', ['addonId' => $addon->id]))
            ->assertForbidden();
    });
});

describe('endorsements', function (): void {
    beforeEach(function (): void {
        $this->addon = Addon::factory()
            ->for(createVisibleModForAddonShow())
            ->published()
            ->withVersions(1)
            ->create(['endorsements_count' => 31, 'downloads' => 0]);
    });

    it('shows the endorsement count and the endorse button', function (): void {
        $this->get(route('addon.show', [$this->addon->id, $this->addon->slug]))
            ->assertOk()
            ->assertSeeHtml('title="Exactly 31"')
            ->assertSeeLivewire('endorse-button');
    });

    it('refreshes the count when an addon endorsement changes', function (): void {
        $component = Livewire::test('pages::addon.show', ['addonId' => $this->addon->id, 'slug' => $this->addon->slug])
            ->assertSeeHtml('title="Exactly 31"');

        Addon::query()->whereKey($this->addon->id)->update(['endorsements_count' => 77]);

        $component->dispatch('endorsement-changed', kind: 'addon', id: $this->addon->id, endorsed: true)
            ->assertSeeHtml('title="Exactly 77"');
    });

    it('ignores a mod endorsement event carrying the same id', function (): void {
        $component = Livewire::test('pages::addon.show', ['addonId' => $this->addon->id, 'slug' => $this->addon->slug]);

        Addon::query()->whereKey($this->addon->id)->update(['endorsements_count' => 77]);

        $component->dispatch('endorsement-changed', kind: 'mod', id: $this->addon->id, endorsed: true)
            ->assertSeeHtml('title="Exactly 31"')
            ->assertDontSeeHtml('title="Exactly 77"');
    });

    it('hides the endorse button for ignored content', function (): void {
        $user = User::factory()->create();
        $user->ignoreMod($this->addon->mod);

        $this->actingAs($user)
            ->get(route('addon.show', [$this->addon->id, $this->addon->slug]))
            ->assertOk()
            ->assertDontSeeLivewire('endorse-button');
    });

    it('re-authorizes on every request', function (): void {
        $component = Livewire::actingAs(User::factory()->create())
            ->test('pages::addon.show', ['addonId' => $this->addon->id, 'slug' => $this->addon->slug])
            ->assertSuccessful();

        $this->addon->update(['disabled' => true]);

        $component->call('$refresh')->assertForbidden();
    });
});

function unpublishedAddonFor(User $owner, Mod $mod, bool $withVersion): Addon
{
    $addon = Addon::factory()->for($mod)->for($owner, 'owner')->create(['disabled' => false, 'published_at' => null]);

    if ($withVersion) {
        AddonVersion::factory()->for($addon)->create(['disabled' => false, 'published_at' => now()->subDay()]);
    }

    return $addon;
}

// Blaze once hoisted the warning's named actions slot out of its @if, so every warning showed the button.
describe('the Create Version button in the visibility warning', function (): void {
    beforeEach(function (): void {
        $this->versionOwner = User::factory()->withMfa()->create();
        $this->parentMod = Mod::factory()->create(['disabled' => false, 'published_at' => now()->subDay()]);
    });

    // "Create Addon Version" in the page header doesn't contain "Create Version", so the text is unambiguous.
    it('shows only on an addon without versions', function (): void {
        $withVersion = unpublishedAddonFor($this->versionOwner, $this->parentMod, withVersion: true);
        $withoutVersion = unpublishedAddonFor($this->versionOwner, $this->parentMod, withVersion: false);

        $this->actingAs($this->versionOwner)
            ->get(route('addon.show', [$withVersion->id, $withVersion->slug]))
            ->assertSee('Visibility Warning')
            ->assertDontSee('Create Version');

        $this->actingAs($this->versionOwner)
            ->get(route('addon.show', [$withoutVersion->id, $withoutVersion->slug]))
            ->assertSee('Create Version');
    });

    it('hides from a collaborator who cannot upload versions', function (): void {
        $addon = unpublishedAddonFor($this->versionOwner, $this->parentMod, withVersion: false);
        $collaborator = User::factory()->withMfa()->create();
        $addon->addCollaborator($collaborator, [CollaboratorPermission::EditDetails]);

        $this->actingAs($collaborator)
            ->get(route('addon.show', [$addon->id, $addon->slug]))
            ->assertSee('Visibility Warning')
            ->assertDontSee('Create Version');
    });
});
