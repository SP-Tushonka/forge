<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Models\Mod;
use App\Models\User;

/**
 * @param  list<User>  $members
 * @param  list<CollaboratorPermission>  $permissions
 */
function collaboratorListMod(array $members, array $permissions): Mod
{
    $mod = modWithIssues(['owner_id' => User::factory()->create(['name' => 'Owner Olga'])->id]);

    foreach ($members as $member) {
        $mod->addCollaborator($member, $permissions);
    }

    return $mod;
}

beforeEach(function (): void {
    config()->set('honeypot.enabled', false);
});

it('keeps every name in one comma-separated list when a member is staff', function (): void {
    // A staff name carries a role-icon tooltip whose block-level content must not end the list early.
    $mod = collaboratorListMod([
        User::factory()->create(['name' => 'Lua']),
        User::factory()->moderator()->create(['name' => 'StaffSam']),
        User::factory()->create(['name' => 'Zed']),
    ], CollaboratorPermission::collaboratorPreset());
    $this->actingAs($mod->owner);

    $page = visit(route('mod.show', [$mod->id, $mod->slug]))->on()->desktop()->assertPresent('@collaborators');

    $list = $page->script(<<<'JS'
        (() => {
            const items = [...document.querySelector('[data-test="collaborators"] h3').nextElementSibling.children];
            return {
                count: items.length,
                commas: items.slice(0, -1).every(item => getComputedStyle(item, '::after').content === '", "'),
            };
        })()
        JS);

    expect($list)->toBe(['count' => 3, 'commas' => true]);
});

it('never overflows the Details panel on a phone with a long unbroken username', function (): void {
    $mod = collaboratorListMod(
        [User::factory()->create(['name' => str_repeat('LongUnbrokenName', 3)])],
        [CollaboratorPermission::ManageVersions],
    );
    $this->actingAs($mod->owner);

    $page = visit(route('mod.show', [$mod->id, $mod->slug]))
        ->on()->mobile()
        ->resize(360, 800)
        ->assertPresent('@maintainers');

    $fits = $page->script(<<<'JS'
        (() => {
            const panel = document.querySelector('[data-test="details-panel"]');
            return panel.scrollWidth <= panel.clientWidth;
        })()
        JS);

    expect($fits)->toBeTrue();
});
