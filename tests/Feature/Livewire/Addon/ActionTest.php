<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Enums\TrackingEventType;
use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\License;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\SptVersion;
use App\Models\TrackingEvent;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Queue;
use Laravel\Scout\Jobs\MakeSearchable;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->withoutDefer();
});

/**
 * Build the action component mount props for the given addon.
 *
 * @return array<string, mixed>
 */
function getAddonActionProps(Addon $addon, ?bool $published = null): array
{
    return [
        'addonId' => $addon->id,
        'addonName' => $addon->name,
        'addonDisabled' => (bool) $addon->disabled,
        'addonPublished' => $published ?? ((bool) $addon->published_at && $addon->published_at <= now()),
        'addonDetached' => false,
    ];
}

describe('mounting', function (): void {
    it('mounts the component with the provided addon', function (): void {
        $user = User::factory()->create();
        $license = License::factory()->create();
        $mod = Mod::withoutEvents(fn (): Mod => Mod::factory()->recycle([$user, $license])->create());

        // Use withoutEvents to skip the factory's afterCreating SourceCodeLink callback.
        $addon = Addon::withoutEvents(fn (): Addon => Addon::factory()
            ->recycle([$mod, $user, $license])
            ->create());

        Livewire::test('addon.action', getAddonActionProps($addon))
            ->assertSet('addon.id', $addon->id);
    });
});

describe('visibility', function (): void {
    it('displays on addon detail pages for addon owners', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create();
        $addon = Addon::factory()->create(['mod_id' => $mod->id, 'owner_id' => $owner->id]);

        $this->actingAs($owner)
            ->get(route('addon.show', [$addon->id, $addon->slug]))
            ->assertSeeLivewire('addon.action');
    });

    it('displays on addon detail pages for administrators', function (): void {
        $user = User::factory()->admin()->create();
        $mod = Mod::factory()->create();
        $addon = Addon::factory()->create(['mod_id' => $mod->id]);

        $this->actingAs($user)
            ->get(route('addon.show', [$addon->id, $addon->slug]))
            ->assertSeeLivewire('addon.action');
    });

    it('does not display on addon detail pages for normal users', function (): void {
        $owner = User::factory()->create();
        $user = User::factory()->create(['user_role_id' => null]);

        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        $addon = Addon::factory()->create(['mod_id' => $mod->id, 'owner_id' => $owner->id]);

        $this->actingAs($user)
            ->get(route('addon.show', [$addon->id, $addon->slug]))
            ->assertDontSeeLivewire('addon.action');
    });
});

describe('addon deletion from addon detail page', function (): void {
    it('allows administrators to delete an addon from the addon detail page', function (): void {
        $mod = Mod::factory()->create();
        $addon = Addon::factory()->create(['mod_id' => $mod->id]);

        $user = User::factory()->admin()->create();

        Livewire::actingAs($user)
            ->test('pages::addon.show', [
                'addonId' => $addon->id,
                'slug' => $addon->slug,
            ])
            ->call('deleteAddon', $addon, 'addon.show', 'Policy violation', 'Your addon was removed.');

        expect(Addon::query()->find($addon->id))->toBeNull();
    });

    it('prevents normal users from deleting an addon from the addon detail page', function (): void {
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
            ->hasVersions(1, [
                'published_at' => now(),
                'disabled' => false,
            ])
            ->create([
                'mod_id' => $mod->id,
                'published_at' => now(),
                'disabled' => false,
            ]);

        $user = User::factory()->create(['user_role_id' => null]);

        Livewire::actingAs($user)
            ->test('pages::addon.show', [
                'addonId' => $addon->id,
                'slug' => $addon->slug,
            ])
            ->call('deleteAddon', $addon, 'addon.show')
            ->assertForbidden();
    });
});

describe('addon deletion from mod show page', function (): void {
    it('allows administrators to delete an addon from the mod show page', function (): void {
        $mod = Mod::factory()->create();
        $addon = Addon::factory()->create(['mod_id' => $mod->id]);

        $user = User::factory()->admin()->create();

        Livewire::actingAs($user)
            ->test('pages::mod.show', [
                'modId' => $mod->id,
                'slug' => $mod->slug,
            ])
            ->call('deleteAddon', $addon, '', 'Policy violation', 'Your addon was removed.');

        expect(Addon::query()->find($addon->id))->toBeNull();
    });

    it('prevents normal users from deleting an addon from the mod show page', function (): void {
        $user = User::factory()->create(['user_role_id' => null]);

        $sptVersion = SptVersion::factory()->create([
            'version' => '3.10.0',
            'version_major' => 3,
            'version_minor' => 10,
            'version_patch' => 0,
            'mod_count' => 5,
        ]);

        $mod = Mod::factory()->create([
            'owner_id' => User::factory()->create()->id,
            'published_at' => now(),
            'disabled' => false,
        ]);

        // Create a compatible version so the mod is publicly visible.
        $version = ModVersion::factory()->create([
            'mod_id' => $mod->id,
            'published_at' => now(),
            'disabled' => false,
            'spt_version_constraint' => '3.10.0',
        ]);
        $version->sptVersions()->sync($sptVersion->id);

        $addon = Addon::factory()->create(['mod_id' => $mod->id]);

        Livewire::actingAs($user)
            ->test('pages::mod.show', [
                'modId' => $mod->id,
                'slug' => $mod->slug,
            ])
            ->call('deleteAddon', $addon)
            ->assertForbidden();
    });
});

describe('publishing', function (): void {
    it('allows addon owners to publish an addon with a specified date', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create();
        $addon = Addon::factory()->create(['mod_id' => $mod->id, 'owner_id' => $owner->id, 'published_at' => null]);

        $publishDateTime = Date::now()->addHour();
        $publishDate = $publishDateTime->format('Y-m-d');
        $publishTime = $publishDateTime->format('H:i');

        Livewire::actingAs($owner)
            ->test('addon.action', getAddonActionProps($addon, published: false))
            ->set('publishedAtDate', $publishDate)
            ->set('publishedAtTime', $publishTime)
            ->call('publish')
            ->assertSet('addonPublished', true);

        $addon->refresh();
        expect($addon->published_at)->not->toBeNull()
            ->and($addon->published_at->format('Y-m-d H:i:s'))->toBe(Date::parse($publishDate.' '.$publishTime)->format('Y-m-d H:i:s'));
    });

    it('allows addon owners to unpublish an addon', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create();
        $addon = Addon::factory()->create(['mod_id' => $mod->id, 'owner_id' => $owner->id, 'published_at' => Date::now()]);

        Livewire::actingAs($owner)
            ->test('addon.action', getAddonActionProps($addon, published: true))
            ->call('unpublish')
            ->assertSet('addonPublished', false);

        $addon->refresh();
        expect($addon->published_at)->toBeNull();
    });

    it('prevents unauthorized users from publishing/unpublishing addons', function (): void {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $mod = Mod::factory()->create();
        $addon = Addon::factory()->create(['mod_id' => $mod->id, 'owner_id' => $owner->id]);

        $publishDate = Date::now()->format('Y-m-d');
        $publishTime = Date::now()->format('H:i');

        // Unauthorized publish.
        Livewire::actingAs($otherUser)
            ->test('addon.action', getAddonActionProps($addon, published: false))
            ->set('publishedAtDate', $publishDate)
            ->set('publishedAtTime', $publishTime)
            ->call('publish')
            ->assertForbidden();

        // Unauthorized unpublish.
        Livewire::actingAs($otherUser)
            ->test('addon.action', getAddonActionProps($addon, published: true))
            ->call('unpublish')
            ->assertForbidden();
    });

    it('allows addon authors to publish/unpublish addons', function (): void {
        $owner = User::factory()->create();
        $author = User::factory()->create();
        $mod = Mod::factory()->create();
        $addon = Addon::factory()->create(['mod_id' => $mod->id, 'owner_id' => $owner->id, 'published_at' => null]);
        $addon->addCollaborator($author);

        $publishDate = Date::now()->format('Y-m-d');
        $publishTime = Date::now()->format('H:i');

        // Author can publish.
        Livewire::actingAs($author)
            ->test('addon.action', getAddonActionProps($addon, published: false))
            ->set('publishedAtDate', $publishDate)
            ->set('publishedAtTime', $publishTime)
            ->call('publish')
            ->assertSet('addonPublished', true);

        $addon->refresh();
        expect($addon->published_at)->not->toBeNull();

        // Author can unpublish.
        Livewire::actingAs($author)
            ->test('addon.action', getAddonActionProps($addon, published: true))
            ->call('unpublish')
            ->assertSet('addonPublished', false);

        $addon->refresh();
        expect($addon->published_at)->toBeNull();
    });
});

describe('upload new version menu item', function (): void {
    it('shows upload new version for addon owners with MFA enabled', function (): void {
        $owner = User::factory()->withMfa()->create();
        $mod = Mod::factory()->create();
        $addon = Addon::factory()->create(['mod_id' => $mod->id, 'owner_id' => $owner->id]);

        Livewire::actingAs($owner)
            ->test('addon.action', getAddonActionProps($addon))
            ->call('loadMenu')
            ->assertSee('Upload New Version')
            ->assertSee(route('addon.version.create', $addon->id));
    });

    it('shows upload new version for addon authors with MFA enabled', function (): void {
        $owner = User::factory()->create();
        $author = User::factory()->withMfa()->create();
        $mod = Mod::factory()->create();
        $addon = Addon::factory()->create(['mod_id' => $mod->id, 'owner_id' => $owner->id]);
        $addon->addCollaborator($author);

        Livewire::actingAs($author)
            ->test('addon.action', getAddonActionProps($addon))
            ->call('loadMenu')
            ->assertSee('Upload New Version')
            ->assertSee(route('addon.version.create', $addon->id));
    });

    it('hides upload new version for addon owners without MFA enabled', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create();
        $addon = Addon::factory()->create(['mod_id' => $mod->id, 'owner_id' => $owner->id]);

        Livewire::actingAs($owner)
            ->test('addon.action', getAddonActionProps($addon))
            ->call('loadMenu')
            ->assertDontSee('Upload New Version');
    });

    it('hides upload new version for administrators who are not owners or authors', function (): void {
        $owner = User::factory()->create();
        $admin = User::factory()->admin()->withMfa()->create();
        $mod = Mod::factory()->create();
        $addon = Addon::factory()->create(['mod_id' => $mod->id, 'owner_id' => $owner->id]);

        Livewire::actingAs($admin)
            ->test('addon.action', getAddonActionProps($addon))
            ->call('loadMenu')
            ->assertDontSee('Upload New Version');
    });

    it('hides upload new version for moderators who are not owners or authors', function (): void {
        $owner = User::factory()->create();
        $moderator = User::factory()->moderator()->withMfa()->create();
        $mod = Mod::factory()->create();
        $addon = Addon::factory()->create(['mod_id' => $mod->id, 'owner_id' => $owner->id]);

        Livewire::actingAs($moderator)
            ->test('addon.action', getAddonActionProps($addon))
            ->call('loadMenu')
            ->assertDontSee('Upload New Version');
    });

    it('shows upload new version for administrators who are also owners', function (): void {
        $adminOwner = User::factory()->admin()->withMfa()->create();
        $mod = Mod::factory()->create();
        $addon = Addon::factory()->create(['mod_id' => $mod->id, 'owner_id' => $adminOwner->id]);

        Livewire::actingAs($adminOwner)
            ->test('addon.action', getAddonActionProps($addon))
            ->call('loadMenu')
            ->assertSee('Upload New Version');
    });

    it('shows upload new version for moderators who are also authors', function (): void {
        $owner = User::factory()->create();
        $modAuthor = User::factory()->moderator()->withMfa()->create();
        $mod = Mod::factory()->create();
        $addon = Addon::factory()->create(['mod_id' => $mod->id, 'owner_id' => $owner->id]);
        $addon->addCollaborator($modAuthor);

        Livewire::actingAs($modAuthor)
            ->test('addon.action', getAddonActionProps($addon))
            ->call('loadMenu')
            ->assertSee('Upload New Version');
    });
});

describe('enable/disable', function (): void {
    it('allows administrators to disable addons', function (): void {
        $user = User::factory()->admin()->create();
        $mod = Mod::factory()->create();
        $addon = Addon::factory()->create(['mod_id' => $mod->id, 'disabled' => false]);

        Livewire::actingAs($user)
            ->test('addon.action', getAddonActionProps($addon))
            ->set('moderationReason', 'Policy violation')
            ->set('moderationUserMessage', 'Please fix the listing.')
            ->call('disable')
            ->assertSet('addonDisabled', true);

        $addon->refresh();
        expect($addon->disabled)->toBeTrue();
    });

    it('allows administrators to enable addons', function (): void {
        $user = User::factory()->admin()->create();
        $mod = Mod::factory()->create();
        $addon = Addon::factory()->create(['mod_id' => $mod->id, 'disabled' => true]);

        Livewire::actingAs($user)
            ->test('addon.action', getAddonActionProps($addon))
            ->set('moderationReason', 'Policy violation')
            ->set('moderationUserMessage', 'Please fix the listing.')
            ->call('enable')
            ->assertSet('addonDisabled', false);

        $addon->refresh();
        expect($addon->disabled)->toBeFalse();
    });

    it('prevents normal users from disabling/enabling addons', function (): void {
        $user = User::factory()->create(['user_role_id' => null]);
        $mod = Mod::factory()->create();
        $addon = Addon::factory()->create(['mod_id' => $mod->id, 'disabled' => false]);

        Livewire::actingAs($user)
            ->test('addon.action', getAddonActionProps($addon))
            ->call('disable')
            ->assertForbidden();
    });

    it('allows moderators to disable/enable addons', function (): void {
        $user = User::factory()->moderator()->create();
        $mod = Mod::factory()->create();
        $addon = Addon::factory()->create(['mod_id' => $mod->id, 'disabled' => false]);

        // Moderator can disable.
        Livewire::actingAs($user)
            ->test('addon.action', getAddonActionProps($addon))
            ->set('moderationReason', 'Policy violation')
            ->set('moderationUserMessage', 'Please fix the listing.')
            ->call('disable')
            ->assertSet('addonDisabled', true);

        $addon->refresh();
        expect($addon->disabled)->toBeTrue();

        // Moderator can enable.
        Livewire::actingAs($user)
            ->test('addon.action', getAddonActionProps($addon))
            ->set('moderationReason', 'Policy violation')
            ->set('moderationUserMessage', 'Please fix the listing.')
            ->call('enable')
            ->assertSet('addonDisabled', false);

        $addon->refresh();
        expect($addon->disabled)->toBeFalse();
    });
});

describe('mandatory moderation reason', function (): void {
    it('rejects a staff addon action without a reason and leaves the addon unchanged', function (string $method): void {
        $moderator = User::factory()->moderator()->create();
        $disabled = $method === 'enable';
        $addon = Addon::factory()->create(['mod_id' => Mod::factory()->create()->id, 'disabled' => $disabled]);

        Livewire::actingAs($moderator)
            ->test('addon.action', getAddonActionProps($addon))
            ->set('moderationReason', '   ')
            ->call($method)
            ->assertHasErrors(['moderationReason' => 'required']);

        expect($addon->fresh()->disabled)->toBe($disabled)
            ->and(TrackingEvent::query()->where('visitable_id', $addon->id)->where('is_moderation_action', true)->exists())->toBeFalse();
    })->with(['disable', 'enable']);

    it('does not require a reason when staff act on their own addon', function (): void {
        $admin = User::factory()->admin()->create();
        $addon = Addon::factory()->create([
            'mod_id' => Mod::factory()->create()->id,
            'owner_id' => $admin->id,
            'disabled' => false,
        ]);

        Livewire::actingAs($admin)
            ->test('addon.action', getAddonActionProps($addon))
            ->call('disable')
            ->assertHasNoErrors();

        expect($addon->fresh()->disabled)->toBeTrue();
    });

    it('requires a reason from staff who detach from a parent mod they do not manage', function (): void {
        $moderator = User::factory()->moderator()->create();
        $addon = Addon::factory()->create(['mod_id' => Mod::factory()->create()->id]);

        $component = Livewire::actingAs($moderator)
            ->test('addon.action', getAddonActionProps($addon))
            ->call('detach')
            ->assertHasErrors(['moderationReason' => 'required']);

        expect($addon->fresh()->detached_at)->toBeNull();

        $component->set('moderationReason', 'Wrong parent mod')
            ->call('detach')
            ->assertHasNoErrors();

        $event = TrackingEvent::query()->where('event_name', TrackingEventType::ADDON_DETACH->value)->sole();

        expect($addon->fresh()->detached_at)->not->toBeNull()
            ->and($event->is_moderation_action)->toBeTrue()
            ->and($event->reason)->toBe('Wrong parent mod');
    });

    it('treats staff on the team who are not the owner as moderating', function (): void {
        $moderator = User::factory()->moderator()->create();
        $addon = Addon::factory()->create(['mod_id' => Mod::factory()->create()->id, 'disabled' => false]);
        $addon->addCollaborator($moderator, CollaboratorPermission::applicableTo($addon));

        $component = Livewire::actingAs($moderator)
            ->test('addon.action', getAddonActionProps($addon))
            ->call('disable')
            ->assertHasErrors(['moderationReason' => 'required']);

        expect($addon->fresh()->disabled)->toBeFalse();

        $component->set('moderationReason', 'Malware report')
            ->set('moderationUserMessage', 'Your addon is disabled while we check a report.')
            ->call('disable')
            ->assertHasNoErrors();

        $event = TrackingEvent::query()->where('event_name', TrackingEventType::ADDON_DISABLE->value)->sole();

        expect($addon->fresh()->disabled)->toBeTrue()
            ->and($event->is_moderation_action)->toBeTrue()
            ->and($event->reason)->toBe('Malware report');
    });

    it('rejects a staff delete without a reason', function (): void {
        $mod = Mod::factory()->create();
        $addon = Addon::factory()->create(['mod_id' => $mod->id]);
        $admin = User::factory()->admin()->create();

        Livewire::actingAs($admin)
            ->test('pages::mod.show', [
                'modId' => $mod->id,
                'slug' => $mod->slug,
            ])
            ->call('deleteAddon', $addon, '', '')
            ->assertHasErrors(['reason' => 'required']);

        expect(Addon::query()->find($addon->id))->not->toBeNull();
    });
});

describe('moderation history link', function (): void {
    it("links staff to the addon's moderation history", function (): void {
        $addon = Addon::factory()->create();

        Livewire::actingAs(User::factory()->moderator()->create())
            ->test('addon.action', getAddonActionProps($addon))
            ->call('loadMenu')
            ->assertSee(route('moderation-history', ['type' => 'addon', 'id' => $addon->id]));
    });

    it('does not link owners to moderation history', function (): void {
        $owner = User::factory()->create();
        $addon = Addon::factory()->create(['owner_id' => $owner->id]);

        Livewire::actingAs($owner)
            ->test('addon.action', getAddonActionProps($addon))
            ->call('loadMenu')
            ->assertDontSee('Moderation History');
    });
});

/**
 * A publicly visible parent mod and addon, so the addon page renders for parent-mod members who are not on the addon.
 *
 * @return array{Mod, Addon}
 */
function publiclyVisibleAddonForActionTest(): array
{
    $sptVersion = SptVersion::query()->firstOrCreate(
        ['version' => '3.9.0'],
        SptVersion::factory()->make(['version' => '3.9.0'])->toArray(),
    );

    $mod = Mod::factory()->create(['disabled' => false, 'published_at' => now()->subDay()]);
    $modVersion = ModVersion::factory()->create([
        'mod_id' => $mod->id,
        'disabled' => false,
        'published_at' => now()->subDay(),
        'spt_version_constraint' => '>=3.0.0',
    ]);
    $modVersion->sptVersions()->sync($sptVersion->id);

    $addon = Addon::factory()->for($mod)->published()->withVersions(1)->create([
        'name' => 'Linked Addon',
        'disabled' => false,
    ]);

    return [$mod, $addon];
}

describe('parent mod team', function (): void {
    it('shows Detach to a parent-mod manager who is not on the addon', function (): void {
        [$mod, $addon] = publiclyVisibleAddonForActionTest();
        $manager = User::factory()->create();
        $mod->addCollaborator($manager, [CollaboratorPermission::ManageAddons]);

        $this->actingAs($manager)
            ->get(route('addon.show', [$addon->id, $addon->slug]))
            ->assertOk()
            ->assertSee('Linked Addon')
            ->assertSeeLivewire('addon.action');

        Livewire::actingAs($manager)
            ->test('addon.action', getAddonActionProps($addon))
            ->call('loadMenu')
            ->assertSee('Parent Mod Actions')
            ->assertDontSee('Edit Addon')
            ->call('detach')
            ->assertHasNoErrors();

        expect($addon->fresh()->detached_at)->not->toBeNull()
            ->and(TrackingEvent::query()->where('visitable_id', $addon->id)->where('is_moderation_action', true)->exists())->toBeFalse();
    });

    it('does not offer Detach to a member of the parent mod without Manage addons', function (): void {
        [$mod, $addon] = publiclyVisibleAddonForActionTest();
        $member = User::factory()->create();
        $mod->addCollaborator($member, [CollaboratorPermission::EditDetails]);

        $this->actingAs($member)
            ->get(route('addon.show', [$addon->id, $addon->slug]))
            ->assertOk()
            ->assertSee('Linked Addon')
            ->assertSeeLivewire('ribbon.addon')
            ->assertDontSeeLivewire('addon.action');
    });
});

it('indexes a detached addon only when it is searchable', function (bool $published): void {
    $owner = User::factory()->create();
    $mod = Mod::factory()->create(['owner_id' => $owner->id]);
    $addon = Addon::factory()->for($mod)->create(['owner_id' => $owner->id, 'published_at' => $published ? now()->subDay() : null]);
    AddonVersion::factory()->for($addon)->create(['published_at' => now()->subDay()]);
    Queue::fake();
    config()->set('scout.queue', true);

    Livewire::actingAs($owner)
        ->test('addon.action', getAddonActionProps($addon))
        ->call('detach')
        ->assertHasNoErrors();

    $indexesAddon = fn (MakeSearchable $job): bool => $job->models->first() instanceof Addon;

    $published
        ? Queue::assertPushed(MakeSearchable::class, $indexesAddon)
        : Queue::assertNotPushed(MakeSearchable::class, $indexesAddon);
})->with(['published' => true, 'unpublished' => false]);
