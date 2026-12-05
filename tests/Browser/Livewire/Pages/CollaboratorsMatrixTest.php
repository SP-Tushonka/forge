<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Models\Collaborator;
use App\Models\CollaboratorInvitation;
use App\Models\Mod;
use App\Models\User;

/**
 * Owner, a manager (Ricky) without ViewStats and BanFromIssues, a maintainer (Mira), a collaborator (Lua), a pending
 * invite and six more members with 32-character names: eleven columns in all.
 *
 * @return array{mod: Mod, owner: User, viewer: User, mira: Collaborator, lua: Collaborator, invitation: CollaboratorInvitation}
 */
function collaboratorsMatrixTeam(): array
{
    $owner = User::factory()->create(['name' => 'Owner Olga']);
    $mod = Mod::factory()->create(['owner_id' => $owner->id, 'published_at' => now()->subDay()]);

    $viewer = User::factory()->create(['name' => 'Ricky']);
    $mod->addCollaborator($viewer, array_values(array_filter(
        CollaboratorPermission::cases(),
        fn (CollaboratorPermission $permission): bool => ! in_array(
            $permission,
            [CollaboratorPermission::ViewStats, CollaboratorPermission::BanFromIssues],
            true,
        ),
    )));

    $mira = $mod->addCollaborator(User::factory()->create(['name' => 'Mira']), CollaboratorPermission::maintainerPreset($mod));
    $lua = $mod->addCollaborator(
        User::factory()->create(['name' => 'Lua']),
        [CollaboratorPermission::PinComments, CollaboratorPermission::ModerateComments],
    );

    $invitation = CollaboratorInvitation::factory()
        ->for($mod, 'authorable')
        ->for(User::factory()->create(['name' => 'Pending Pete']))
        ->withPermissions([CollaboratorPermission::PinComments])
        ->create();

    foreach (range(1, 6) as $number) {
        $mod->addCollaborator(
            User::factory()->create(['name' => mb_str_pad('Long Named Member '.$number.' ', 32, 'x')]),
            [CollaboratorPermission::PinComments],
        );
    }

    return ['mod' => $mod, 'owner' => $owner, 'viewer' => $viewer, 'mira' => $mira, 'lua' => $lua, 'invitation' => $invitation];
}

beforeEach(function (): void {
    config()->set('honeypot.enabled', false);
});

it('never scrolls the page sideways on a phone', function (): void {
    $team = collaboratorsMatrixTeam();
    $this->actingAs($team['viewer']);

    $page = visit(route('mod.collaborators', ['modId' => $team['mod']->id, 'slug' => $team['mod']->slug]))
        ->on()->mobile()
        ->resize(360, 800)
        ->assertPresent('@matrix');

    // clientWidth, not innerWidth: a mobile viewport widens innerWidth to fit whatever overflows.
    expect($page->script('document.documentElement.scrollWidth <= document.documentElement.clientWidth'))->toBeTrue();
});

it('never scrolls the page sideways on a phone in the read-only view', function (): void {
    $team = collaboratorsMatrixTeam();
    $this->actingAs($team['mira']->user);

    $page = visit(route('mod.collaborators', ['modId' => $team['mod']->id, 'slug' => $team['mod']->slug]))
        ->on()->mobile()
        ->resize(360, 800)
        ->assertPresent('@matrix');

    expect($page->script('document.documentElement.scrollWidth <= document.documentElement.clientWidth'))->toBeTrue();
});

it('keeps the permission column visible after scrolling the matrix', function (): void {
    $team = collaboratorsMatrixTeam();
    $this->actingAs($team['viewer']);

    $page = visit(route('mod.collaborators', ['modId' => $team['mod']->id, 'slug' => $team['mod']->slug]))
        ->on()->mobile()
        ->resize(360, 800)
        ->assertPresent('@matrix');

    $stuck = $page->script(<<<'JS'
        (() => {
            const matrix = document.querySelector('[data-test="matrix"]');
            matrix.scrollLeft = matrix.scrollWidth;
            const column = matrix.querySelector('tbody th[scope="row"]').getBoundingClientRect();
            return matrix.scrollLeft > 0 && Math.abs(column.left - matrix.getBoundingClientRect().left) < 1;
        })()
        JS);

    expect($stuck)->toBeTrue();
});

it('cannot toggle a locked cell', function (): void {
    $team = collaboratorsMatrixTeam();
    $this->actingAs($team['viewer']);
    $cell = '[data-test="cell-m'.$team['lua']->id.'-view_stats"] ui-checkbox';
    $editable = 'cell-m'.$team['lua']->id.'-edit_details';

    $page = visit(route('mod.collaborators', ['modId' => $team['mod']->id, 'slug' => $team['mod']->slug]))
        ->on()->desktop()
        ->assertPresent('@matrix');

    // Deliberate JS click: a real Playwright click on a disabled ui-checkbox would hang the run. What is tested is
    // that the server never stores the locked cell.
    $page->script(sprintf('document.querySelector(%s).click()', json_encode($cell, JSON_THROW_ON_ERROR)));
    $page->click('[data-test="'.$editable.'"] ui-checkbox')
        ->click('@save');

    waitForWrite($page, fn (): bool => Collaborator::query()->findOrFail($team['lua']->id)->holds(CollaboratorPermission::EditDetails));

    $locked = $page->script(sprintf('document.querySelector(%s).checked', json_encode($cell, JSON_THROW_ON_ERROR)));

    expect($locked)->toBeFalse()
        ->and(Collaborator::query()->findOrFail($team['lua']->id)->holds(CollaboratorPermission::ViewStats))->toBeFalse();
});

it('shows the manage warning when ticking manage collaborators', function (): void {
    $team = collaboratorsMatrixTeam();
    $this->actingAs($team['viewer']);

    $page = visit(route('mod.collaborators', ['modId' => $team['mod']->id, 'slug' => $team['mod']->slug]))
        ->on()->desktop()
        ->assertPresent('@matrix');

    $page->click('[data-test="cell-m'.$team['lua']->id.'-manage_collaborators"] ui-checkbox')
        ->waitForText('Giving Lua Manage collaborators')
        ->assertPresent('@manage-warning')
        ->assertSee('Only Owner Olga or staff can take it away again.');
});

/**
 * A published mod with only its owner, so Invite is enabled.
 */
function collaboratorsInviteMod(): Mod
{
    $owner = User::factory()->create(['name' => 'Owner Olga']);

    return Mod::factory()->create(['owner_id' => $owner->id, 'published_at' => now()->subDay()]);
}

it('keeps a box ticked in the invite dialog across a round trip', function (): void {
    $mod = collaboratorsInviteMod();
    $this->actingAs($mod->owner);

    $page = visit(route('mod.collaborators', ['modId' => $mod->id, 'slug' => $mod->slug]))
        ->on()->desktop()
        ->assertPresent('@matrix')
        ->click('@invite-open')
        ->waitForText('Invite a collaborator')
        ->click('[data-test="invite-box-manage_collaborators"]')
        ->waitForText('Offering Manage collaborators')
        ->click('@invite-send')
        ->waitForText('Choose someone to invite.')
        ->assertVisible('@invite-manage-warning')
        ->click('@invite-preset-collaborator');

    $hidden = fn (): bool => (bool) $page->script('document.querySelector(\'[data-test="invite-manage-warning"]\').offsetParent === null');
    waitForWrite($page, $hidden);

    $page->assertMissing('@invite-manage-warning');
});

it('never scrolls the page sideways with the invite dialog open on a phone', function (): void {
    $mod = collaboratorsInviteMod();
    $this->actingAs($mod->owner);

    $page = visit(route('mod.collaborators', ['modId' => $mod->id, 'slug' => $mod->slug]))
        ->on()->mobile()
        ->resize(360, 800)
        ->assertPresent('@matrix')
        ->click('@invite-open')
        ->waitForText('Invite a collaborator');

    // The open dialog is fixed in the top layer, so the document's scrollWidth never sees it: measure the dialog.
    $fits = $page->script(<<<'JS'
        (() => {
            const dialog = document.querySelector('dialog[data-modal="collaborator-invite"]');
            return dialog.open
                && dialog.scrollWidth <= dialog.clientWidth
                && dialog.getBoundingClientRect().right <= document.documentElement.clientWidth;
        })()
        JS);

    expect($fits)->toBeTrue();
});

it('saves a change and survives a reload', function (): void {
    $team = collaboratorsMatrixTeam();
    $this->actingAs($team['viewer']);
    $url = route('mod.collaborators', ['modId' => $team['mod']->id, 'slug' => $team['mod']->slug]);
    $cell = '[data-test="cell-m'.$team['lua']->id.'-edit_details"] ui-checkbox';

    $page = visit($url)
        ->on()->desktop()
        ->assertPresent('@matrix');

    $page->click($cell)->click('@save');

    waitForWrite($page, fn (): bool => Collaborator::query()->findOrFail($team['lua']->id)->holds(CollaboratorPermission::EditDetails));

    expect(Collaborator::query()->findOrFail($team['lua']->id)->holds(CollaboratorPermission::EditDetails))->toBeTrue();

    $page->navigate($url)->assertPresent('@matrix');

    expect($page->script(sprintf('document.querySelector(%s).checked', json_encode($cell, JSON_THROW_ON_ERROR))))->toBeTrue();
});
