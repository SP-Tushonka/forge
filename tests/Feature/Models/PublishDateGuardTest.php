<?php

declare(strict_types=1);

use App\Actions\Staff\UnblockFromPublishing;
use App\Enums\PublishingBlockKind;
use App\Models\Addon;
use App\Models\License;
use App\Models\Mod;
use App\Models\PublishingBlock;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function (): void {
    Queue::fake();
    $this->withoutDefer();
    config()->set('honeypot.enabled', false);
});

/**
 * An unpublished mod or addon whose owner has been blocked from that kind.
 *
 * @param  array<string, mixed>  $attributes
 */
function blockedOwnersDraft(PublishingBlockKind $kind, ?User $owner = null, array $attributes = []): Mod|Addon
{
    $owner ??= User::factory()->create();
    $subject = $kind->model()::factory()->create(['owner_id' => $owner->id, 'published_at' => null, ...$attributes]);
    PublishingBlock::factory()->for($owner)->create(['kind' => $kind]);

    return $subject;
}

function teammateOf(Mod|Addon $subject): User
{
    // MFA, so the menu offers Upload New Version and the menu test can tell it loaded.
    $member = User::factory()->withMfa()->create();
    $subject->addCollaborator($member);

    return $member;
}

/**
 * The action menu component for a draft and its mount props.
 *
 * @return array{0: string, 1: array<string, mixed>}
 */
function actionMenuFor(Mod|Addon $subject): array
{
    return $subject instanceof Mod
        ? ['mod.action', [
            'modId' => $subject->id,
            'modName' => $subject->name,
            'modFeatured' => false,
            'modDisabled' => false,
            'modPublished' => false,
        ]]
        : ['addon.action', [
            'addonId' => $subject->id,
            'addonName' => $subject->name,
            'addonDisabled' => false,
            'addonPublished' => false,
            'addonDetached' => false,
        ]];
}

/**
 * What a block does to something already published.
 */
function blockAndUnpublish(Mod|Addon $subject, PublishingBlockKind $kind): void
{
    PublishingBlock::factory()->create(['user_id' => $subject->owner_id, 'kind' => $kind]);

    $subject->newQueryWithoutScopes()->whereKey($subject->id)->update([
        'published_at' => null,
        'pre_block_published_at' => $subject->published_at,
    ]);
}

it('refuses to publish while the owner is blocked', function (PublishingBlockKind $kind): void {
    $subject = blockedOwnersDraft($kind);
    $subject->published_at = now();

    expect(fn (): bool => $subject->save())
        ->toThrow(AuthorizationException::class, sprintf("This %s can't be published right now.", $kind->value))
        ->and($subject->fresh()->published_at)->toBeNull();
})->with(PublishingBlockKind::cases());

it('says staff unpublished it only when a block did', function (PublishingBlockKind $kind): void {
    $subject = blockedOwnersDraft($kind);

    expect($subject->publishingRefusedMessage())->toBe(sprintf("This %s can't be published right now.", $kind->value));

    $subject->pre_block_published_at = now()->subWeek();

    expect($subject->publishingRefusedMessage())
        ->toBe(sprintf("This %s was unpublished by staff. It can't be published right now.", $kind->value));
})->with(PublishingBlockKind::cases());

it('allows other edits while the owner is blocked', function (PublishingBlockKind $kind): void {
    $subject = blockedOwnersDraft($kind);
    $subject->name = 'Renamed While Blocked';
    $subject->save();

    expect($subject->fresh()->name)->toBe('Renamed While Blocked');
})->with(PublishingBlockKind::cases());

it('hides and refuses the publish action for a teammate', function (PublishingBlockKind $kind): void {
    $subject = blockedOwnersDraft($kind);
    $member = teammateOf($subject);
    [$component, $props] = actionMenuFor($subject);

    Livewire::actingAs($member)
        ->test($component, $props)
        ->call('loadMenu')
        ->assertSee('Upload New Version')
        ->assertDontSeeHtml(sprintf("name: '%s-action-publish-%d'", $kind->value, $subject->id))
        ->call('publish')
        ->assertForbidden();

    expect($subject->fresh()->published_at)->toBeNull();
})->with(PublishingBlockKind::cases());

it('refuses verify license and republish for a teammate', function (): void {
    $license = License::query()->firstOrCreate(['name' => License::CUSTOM_NAME], ['link' => '']);
    $mod = blockedOwnersDraft(PublishingBlockKind::Mod, attributes: [
        'license_id' => $license->id,
        'license_unpublished_at' => now()->subDay(),
    ]);

    Livewire::actingAs(teammateOf($mod))
        ->test('pages::mod.show', ['modId' => $mod->id, 'slug' => $mod->slug])
        ->assertDontSeeHtml('data-test="verify-license-button"')
        ->call('verifyLicenseAndRepublish')
        ->assertForbidden();

    expect($mod->fresh()->published_at)->toBeNull();
});

it('explains on the page why a teammate cannot publish', function (PublishingBlockKind $kind): void {
    $subject = blockedOwnersDraft($kind);

    $this->actingAs(teammateOf($subject))
        ->get(route($kind->value.'.show', [$subject->id, $subject->slug]))
        ->assertOk()
        ->assertSee($subject->publishingRefusedMessage())
        ->assertDontSee(sprintf('This %s is unpublished.', $kind->value));
})->with(PublishingBlockKind::cases());

it('keeps the mod down when a teammate saves an edit form opened before the block', function (): void {
    $mod = Mod::factory()->create(['published_at' => now()->subWeek()]);

    $form = Livewire::actingAs(teammateOf($mod))
        ->test('pages::mod.edit', ['modId' => $mod->id])
        ->assertNotSet('publishedAtDate', null);

    blockAndUnpublish($mod, PublishingBlockKind::Mod);

    $form->set('name', 'Renamed By Teammate')
        ->set('sourceCodeLinks', [['key' => 'link-0', 'url' => 'https://github.com/example/repo', 'label' => '']])
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect();

    $mod = $mod->fresh();
    expect($mod->name)->toBe('Renamed By Teammate')
        ->and($mod->published_at)->toBeNull()
        ->and($mod->pre_block_published_at)->not->toBeNull();
});

it('keeps the addon down in the same case', function (): void {
    $addon = Addon::factory()->create(['published_at' => now()->subWeek()]);

    $form = Livewire::actingAs(teammateOf($addon))
        ->test('pages::addon.edit', ['addonId' => $addon->id])
        ->assertNotSet('publishedAtDate', null);

    blockAndUnpublish($addon, PublishingBlockKind::Addon);

    $form->set('name', 'Renamed By Teammate')
        ->set('sourceCodeLinks', [['key' => 'link-0', 'url' => 'https://github.com/example/repo', 'label' => '']])
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect();

    $addon = $addon->fresh();
    expect($addon->name)->toBe('Renamed By Teammate')
        ->and($addon->published_at)->toBeNull()
        ->and($addon->pre_block_published_at)->not->toBeNull();
});

it('keeps the restored date when a form opened during the block is saved after the lift', function (PublishingBlockKind $kind): void {
    $subject = $kind->model()::factory()->create(['published_at' => now()->subWeek()]);
    $published = $subject->fresh()->published_at;
    $member = teammateOf($subject);
    blockAndUnpublish($subject, $kind);

    $form = Livewire::actingAs($member)
        ->test(sprintf('pages::%s.edit', $kind->value), [$kind->value.'Id' => $subject->id])
        ->assertSet('publishedAtDate', null);

    $staff = User::factory()->admin()->create();
    $this->actingAs($staff);
    resolve(UnblockFromPublishing::class)->execute($staff, User::query()->findOrFail($subject->owner_id), $kind, true, 'Sorted out', 'Welcome back.');
    $this->actingAs($member);

    $form->set('name', 'Renamed By Teammate')
        ->set('sourceCodeLinks', [['key' => 'link-0', 'url' => 'https://github.com/example/repo', 'label' => '']])
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect();

    $subject = $subject->fresh();
    expect($subject->name)->toBe('Renamed By Teammate')
        ->and($subject->published_at)->toEqual($published);
})->with(PublishingBlockKind::cases());

it('keeps the publish date set while the owner held a role once the role is gone', function (PublishingBlockKind $kind): void {
    $owner = User::factory()->moderator()->create();
    $subject = blockedOwnersDraft($kind, $owner);
    // Seconds the form cannot hold, so rebuilding the date from its fields would show.
    $subject->published_at = now()->subWeek()->setSecond(30);
    $subject->save();
    $published = $subject->fresh()->published_at;
    User::query()->whereKey($owner->id)->update(['user_role_id' => null]);

    Livewire::actingAs(teammateOf($subject))
        ->test(sprintf('pages::%s.edit', $kind->value), [$kind->value.'Id' => $subject->id])
        ->set('name', 'Renamed By Teammate')
        ->set('sourceCodeLinks', [['key' => 'link-0', 'url' => 'https://github.com/example/repo', 'label' => '']])
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect();

    $subject = $subject->fresh();
    expect($subject->name)->toBe('Renamed By Teammate')
        ->and($subject->published_at)->toEqual($published);
})->with(PublishingBlockKind::cases());

it("lets staff edit a blocked owner's mod in the staff mod tool", function (): void {
    $mod = blockedOwnersDraft(PublishingBlockKind::Mod, attributes: ['pre_block_published_at' => now()->subWeek()]);

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('admin.staff-tools.mod-tool', ['modId' => $mod->id])
        ->set('name', 'Renamed By Staff')
        ->set('publishedAtDate', now()->format('Y-m-d'))
        ->set('sourceCodeLinks', [['key' => 'link-0', 'url' => 'https://github.com/example/repo', 'label' => '']])
        ->set('reason', 'Testing')
        ->call('saveDetails')
        ->assertHasNoErrors();

    $mod = $mod->fresh();
    expect($mod->name)->toBe('Renamed By Staff')
        ->and($mod->published_at)->toBeNull()
        ->and($mod->pre_block_published_at)->not->toBeNull();
});

it('shows the note instead of the date fields', function (PublishingBlockKind $kind): void {
    $subject = blockedOwnersDraft($kind);

    Livewire::actingAs(teammateOf($subject))
        ->test(sprintf('pages::%s.edit', $kind->value), [$kind->value.'Id' => $subject->id])
        ->assertSee('Publish Date')
        ->assertSee($subject->publishingRefusedMessage())
        ->assertDontSee(sprintf('Leave blank to keep the %s unpublished', $kind->value))
        ->assertDontSeeHtml('wire:model="publishedAtDate"');
})->with(PublishingBlockKind::cases());

it('refuses a mod or addon that lost its owner after a block', function (PublishingBlockKind $kind): void {
    $subject = $kind->model()::factory()->create([
        'owner_id' => null,
        'published_at' => null,
        'pre_block_published_at' => now()->subWeek(),
    ]);
    [$component, $props] = actionMenuFor($subject);

    Livewire::actingAs(teammateOf($subject))
        ->test($component, $props)
        ->call('loadMenu')
        ->assertDontSeeHtml(sprintf("name: '%s-action-publish-%d'", $kind->value, $subject->id))
        ->call('publish')
        ->assertForbidden();

    $subject->published_at = now();

    expect(fn (): bool => $subject->save())->toThrow(AuthorizationException::class)
        ->and($subject->fresh()->published_at)->toBeNull();
})->with(PublishingBlockKind::cases());

it('allows an ownerless mod or addon no block touched', function (PublishingBlockKind $kind): void {
    $subject = $kind->model()::factory()->create(['owner_id' => null, 'published_at' => null]);
    [$component, $props] = actionMenuFor($subject);

    Livewire::actingAs(teammateOf($subject))
        ->test($component, $props)
        ->call('loadMenu')
        ->assertSeeHtml(sprintf("name: '%s-action-publish-%d'", $kind->value, $subject->id))
        ->call('publish')
        ->assertHasNoErrors();

    expect($subject->fresh()->published_at)->not->toBeNull();
})->with(PublishingBlockKind::cases());

it('lets a blocked owner with a role publish, and drops the remembered date', function (PublishingBlockKind $kind): void {
    $subject = blockedOwnersDraft($kind, User::factory()->moderator()->create(), ['pre_block_published_at' => now()->subWeek()]);
    $subject->published_at = now();
    $subject->save();

    $subject = $subject->fresh();
    expect($subject->published_at)->not->toBeNull()
        ->and($subject->pre_block_published_at)->toBeNull();
})->with(PublishingBlockKind::cases());

it('publishes normally for everyone else', function (PublishingBlockKind $kind, PublishingBlockKind $otherKind): void {
    $owner = User::factory()->create();
    $subject = $kind->model()::factory()->create(['owner_id' => $owner->id, 'published_at' => null]);
    PublishingBlock::factory()->for($owner)->create(['kind' => $otherKind]);
    [$component, $props] = actionMenuFor($subject);

    Livewire::actingAs(teammateOf($subject))
        ->test($component, $props)
        ->call('loadMenu')
        ->assertSeeHtml(sprintf("name: '%s-action-publish-%d'", $kind->value, $subject->id))
        ->call('publish')
        ->assertHasNoErrors();

    expect($subject->fresh()->published_at)->not->toBeNull();
})->with([
    'mod, owner blocked from addons' => [PublishingBlockKind::Mod, PublishingBlockKind::Addon],
    'addon, owner blocked from mods' => [PublishingBlockKind::Addon, PublishingBlockKind::Mod],
]);
