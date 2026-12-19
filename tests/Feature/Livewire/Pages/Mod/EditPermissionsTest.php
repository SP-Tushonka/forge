<?php

declare(strict_types=1);

use App\Actions\Collaborators\RemoveCollaborator;
use App\Enums\CollaboratorPermission;
use App\Models\Mod;
use App\Models\ModCategory;
use App\Models\SptVersion;
use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function (): void {
    config()->set('honeypot.enabled', false);
    Notification::fake();
});

it('removed member cannot save the edit page', function (): void {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $mod = Mod::factory()->recycle($owner)->create(['name' => 'Original Name']);
    $membership = $mod->addCollaborator($member, [CollaboratorPermission::EditDetails]);

    $page = Livewire::actingAs($member)
        ->test('pages::mod.edit', ['modId' => $mod->id])
        ->set('name', 'Renamed After Removal');

    resolve(RemoveCollaborator::class)->execute($membership, $owner);

    $page->call('save')->assertForbidden();

    expect($mod->fresh()->name)->toBe('Original Name');
});

it('shows no bans link to a member who can manage no bans', function (): void {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $mod = Mod::factory()->recycle($owner)->create();
    $mod->addCollaborator($member, [CollaboratorPermission::EditDetails]);

    $this->actingAs($member)
        ->get('/mod/'.$mod->id.'/edit')
        ->assertOk()
        ->assertDontSeeLivewire('mod.issue-bans')
        ->assertDontSeeHtml('data-test="bans-link"');
});

it('links ban managers to the Collaborators page instead of listing issue bans', function (CollaboratorPermission $box): void {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $mod = Mod::factory()->recycle($owner)->create();
    $mod->addCollaborator($member, [CollaboratorPermission::EditDetails, $box]);

    $this->actingAs($member)
        ->get('/mod/'.$mod->id.'/edit')
        ->assertOk()
        ->assertDontSeeLivewire('mod.issue-bans')
        ->assertDontSee('Issue Bans')
        ->assertSeeHtml('data-test="bans-link"')
        ->assertSee(route('mod.collaborators', ['modId' => $mod->id, 'slug' => $mod->slug]).'#bans', false);
})->with([
    'Ban from issues' => CollaboratorPermission::BanFromIssues,
    'Ban from commenting' => CollaboratorPermission::BanFromComments,
]);

it('refuses the edit page to a member without Edit details', function (): void {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $mod = Mod::factory()->recycle($owner)->create();
    $mod->addCollaborator($member, [CollaboratorPermission::ManageVersions]);

    $this->actingAs($member)
        ->get('/mod/'.$mod->id.'/edit')
        ->assertForbidden();
});

it('asks an uploader without Edit details to have a teammate set the GUID', function (): void {
    SptVersion::factory()->create(['version' => '4.0.0']);
    $owner = User::factory()->create();
    $uploader = User::factory()->withMfa()->create();
    $mod = Mod::factory()->recycle($owner)->create(['guid' => '']);
    $mod->addCollaborator($uploader, [CollaboratorPermission::ManageVersions]);

    Livewire::actingAs($uploader)
        ->test('pages::mod-version.create', ['mod' => $mod])
        ->set('sptVersionConstraint', '~4.0.0')
        ->assertSee('Ask a teammate with Edit details to set the GUID.')
        ->set('newModGuid', 'com.uploader.guid')
        ->call('save')
        ->assertHasErrors('newModGuid')
        ->call('saveGuid')
        ->assertForbidden();

    expect($mod->fresh()->guid ?? '')->toBeEmpty()
        ->and($mod->versions()->count())->toBe(0);
});

it('asks an uploader without Edit details to have a teammate set the category', function (): void {
    $owner = User::factory()->create();
    $uploader = User::factory()->withMfa()->create();
    $mod = Mod::factory()->recycle($owner)->create(['category_id' => null]);
    $mod->addCollaborator($uploader, [CollaboratorPermission::ManageVersions]);

    Livewire::actingAs($uploader)
        ->test('pages::mod-version.create', ['mod' => $mod])
        ->assertSeeHtml('data-test="category-needs-edit-details"')
        ->set('newModCategoryId', (string) ModCategory::factory()->create()->id)
        ->call('saveCategory')
        ->assertForbidden();

    expect($mod->fresh()->category_id)->toBeNull();
});
