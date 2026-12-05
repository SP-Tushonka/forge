<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Models\Addon;
use App\Models\Collaborator;
use App\Models\CollaboratorInvitation;
use App\Models\CommentBan;
use App\Models\Mod;
use App\Models\ModIssueBan;
use App\Models\User;

/**
 * Throwaway: captures the Collaborators page in each viewer's role, on desktop and a 360px phone, for sign-off. Not a
 * behavioural test. The default team fills all 10 places; pass fewer long-named members to leave room to invite.
 *
 * @return array{mod: Mod, owner: User, manager: User, mira: User, lua: Collaborator, invitee: User, invitation: CollaboratorInvitation}
 */
function collaboratorsLookTeam(int $longNamedMembers = 6): array
{
    $owner = User::factory()->create(['name' => 'Owner Olga']);
    $mod = Mod::factory()->create(['name' => 'Collaborators Preview', 'owner_id' => $owner->id, 'published_at' => now()->subDay()]);

    $manager = User::factory()->create(['name' => 'Ricky']);
    $mod->addCollaborator($manager, array_values(array_filter(
        CollaboratorPermission::cases(),
        fn (CollaboratorPermission $permission): bool => ! in_array(
            $permission,
            [CollaboratorPermission::ViewStats, CollaboratorPermission::BanFromIssues],
            true,
        ),
    )));

    $mira = User::factory()->create(['name' => 'Mira']);
    $mod->addCollaborator($mira, CollaboratorPermission::maintainerPreset($mod));
    $lua = $mod->addCollaborator(
        User::factory()->create(['name' => 'Lua']),
        [CollaboratorPermission::PinComments, CollaboratorPermission::ModerateComments],
    );

    $invitee = User::factory()->create(['name' => 'Pending Pete']);
    $invitation = CollaboratorInvitation::factory()
        ->for($mod, 'authorable')
        ->for($invitee)
        ->for($owner, 'invitedBy')
        ->withPermissions(CollaboratorPermission::maintainerPreset($mod))
        ->create();

    $longNames = [
        'AuroraBorealisModdingCollective',
        'Bramblethorn_TarkovTweaks_2026',
        'CinderfallTheQuartermasterOfSPT',
        'DovetailLogisticsAndAmmoBalance',
        'EmberglowRaidTimerEnthusiast',
        'FjordlandsCustomTradersWorkshop',
    ];

    foreach (array_slice($longNames, 0, $longNamedMembers) as $name) {
        $mod->addCollaborator(User::factory()->create(['name' => $name]), [CollaboratorPermission::PinComments]);
    }

    return compact('mod', 'owner', 'manager', 'mira', 'lua', 'invitee', 'invitation');
}

beforeEach(function (): void {
    config()->set('honeypot.enabled', false);
});

$skip = 'Set CAPTURE_COLLABORATORS=1 to regenerate the preview images.';

it('captures the manager view', function (): void {
    $team = collaboratorsLookTeam();
    $this->actingAs($team['manager']);
    $url = route('mod.collaborators', ['modId' => $team['mod']->id, 'slug' => $team['mod']->slug]);
    // Pending invites are the last columns.
    $scrollToEnd = 'document.querySelector(\'[data-test="matrix"]\').scrollLeft = 1e6';

    visit($url)->on()->desktop()->assertPresent('@matrix')->screenshot(true, 'collaborators-manager-desktop');
    visit($url)->on()->mobile()->resize(360, 800)->assertPresent('@matrix')->screenshot(true, 'collaborators-manager-mobile');

    $page = visit($url)->on()->desktop()->assertPresent('@matrix');
    $page->script($scrollToEnd);
    $page->screenshot(true, 'collaborators-manager-desktop-scrolled');

    $page = visit($url)->on()->mobile()->resize(360, 800)->assertPresent('@matrix');
    $page->script($scrollToEnd);
    $page->screenshot(true, 'collaborators-manager-mobile-scrolled');
})->skip(! env('CAPTURE_COLLABORATORS', false), $skip);

it('captures the manage warning', function (): void {
    $team = collaboratorsLookTeam();
    $this->actingAs($team['manager']);
    $url = route('mod.collaborators', ['modId' => $team['mod']->id, 'slug' => $team['mod']->slug]);
    $cell = '[data-test="cell-m'.$team['lua']->id.'-manage_collaborators"] ui-checkbox';

    visit($url)->on()->desktop()->assertPresent('@matrix')
        ->click($cell)
        ->waitForText('Giving Lua Manage collaborators')
        ->assertPresent('@manage-warning')
        ->screenshot(true, 'collaborators-warning-desktop');

    visit($url)->on()->mobile()->resize(360, 800)->assertPresent('@matrix')
        ->click($cell)
        ->waitForText('Giving Lua Manage collaborators')
        ->assertPresent('@manage-warning')
        ->screenshot(true, 'collaborators-warning-mobile');
})->skip(! env('CAPTURE_COLLABORATORS', false), $skip);

it('captures the owner view', function (): void {
    $team = collaboratorsLookTeam();
    $this->actingAs($team['owner']);
    $url = route('mod.collaborators', ['modId' => $team['mod']->id, 'slug' => $team['mod']->slug]);

    visit($url)->on()->desktop()->assertPresent('@matrix')->screenshot(true, 'collaborators-owner-desktop');
    visit($url)->on()->mobile()->resize(360, 800)->assertPresent('@matrix')->screenshot(true, 'collaborators-owner-mobile');
})->skip(! env('CAPTURE_COLLABORATORS', false), $skip);

it('captures the read-only member view', function (): void {
    $team = collaboratorsLookTeam();
    $this->actingAs($team['mira']);
    $url = route('mod.collaborators', ['modId' => $team['mod']->id, 'slug' => $team['mod']->slug]);

    visit($url)->on()->desktop()->assertPresent('@matrix')->screenshot(true, 'collaborators-member-desktop');
    visit($url)->on()->mobile()->resize(360, 800)->assertPresent('@matrix')->screenshot(true, 'collaborators-member-mobile');
})->skip(! env('CAPTURE_COLLABORATORS', false), $skip);

it('captures the staff view with the staff panel', function (): void {
    $team = collaboratorsLookTeam();
    $this->actingAs(User::factory()->moderator()->create());
    $url = route('mod.collaborators', ['modId' => $team['mod']->id, 'slug' => $team['mod']->slug]);

    visit($url)->on()->desktop()->assertPresent('@staff-panel')->screenshot(true, 'collaborators-staff-desktop');
    visit($url)->on()->mobile()->resize(360, 800)->assertPresent('@staff-panel')->screenshot(true, 'collaborators-staff-mobile');
})->skip(! env('CAPTURE_COLLABORATORS', false), $skip);

it('captures the invite modal', function (): void {
    // Nine places used, so Invite is enabled. The modal overlays the viewport, so these two stay viewport-sized.
    $team = collaboratorsLookTeam(longNamedMembers: 5);
    $this->actingAs($team['manager']);
    $url = route('mod.collaborators', ['modId' => $team['mod']->id, 'slug' => $team['mod']->slug]);

    visit($url)->on()->desktop()->assertPresent('@matrix')
        ->click('@invite-open')
        ->waitForText('Invite a collaborator')
        ->wait(0.5)
        ->screenshot(false, 'collaborators-invite-desktop');

    visit($url)->on()->mobile()->resize(360, 800)->assertPresent('@matrix')
        ->click('@invite-open')
        ->waitForText('Invite a collaborator')
        ->wait(0.5)
        ->screenshot(false, 'collaborators-invite-mobile');
})->skip(! env('CAPTURE_COLLABORATORS', false), $skip);

it('captures the bans section', function (): void {
    $owner = User::factory()->create(['name' => 'Owner Olga']);
    $mod = modWithIssues(['name' => 'Collaborators Preview', 'owner_id' => $owner->id]);
    $commentBan = CommentBan::factory()->for($mod, 'bannable')->create([
        'user_id' => User::factory()->create(['name' => 'Troll Tom'])->id,
        'banned_by' => $owner->id,
        'reason' => 'Posting invite links under every release.',
        'expires_at' => now()->addDays(30),
    ]);
    $issueBan = ModIssueBan::factory()->for($mod)->for(User::factory()->create(['name' => 'Issue Spammer']), 'user')->create([
        'banned_by' => $owner->id,
        'reason' => 'Opened the same crash report twelve times.',
    ]);
    $this->actingAs($owner);
    $url = route('mod.collaborators', ['modId' => $mod->id, 'slug' => $mod->slug]);

    visit($url)->on()->desktop()
        ->assertPresent('@comment-ban-'.$commentBan->id)
        ->assertPresent('@issue-unban-'.$issueBan->id)
        ->screenshot(true, 'collaborators-bans-desktop');

    visit($url)->on()->mobile()->resize(360, 800)
        ->assertPresent('@comment-ban-'.$commentBan->id)
        ->assertPresent('@issue-unban-'.$issueBan->id)
        ->screenshot(true, 'collaborators-bans-mobile');
})->skip(! env('CAPTURE_COLLABORATORS', false), $skip);

it('captures the banned notice on a mod page', function (): void {
    $mod = modWithIssues(['name' => 'Collaborators Preview']);
    $banned = User::factory()->create(['name' => 'Troll Tom']);
    CommentBan::factory()->for($mod, 'bannable')->create([
        'user_id' => $banned->id,
        'banned_by' => $mod->owner_id,
        'expires_at' => now()->addDays(7),
    ]);
    $this->actingAs($banned);
    $url = $mod->detail_url.'#comments';

    visit($url)->on()->desktop()->assertPresent('@comment-banned-notice')->screenshot(true, 'comment-banned-notice-desktop');
    visit($url)->on()->mobile()->resize(360, 800)->assertPresent('@comment-banned-notice')->screenshot(true, 'comment-banned-notice-mobile');
})->skip(! env('CAPTURE_COLLABORATORS', false), $skip);

it('captures the public Details panel', function (): void {
    $owner = User::factory()->create(['name' => 'Owner Olga']);
    $mod = modWithIssues(['name' => 'Collaborators Preview', 'owner_id' => $owner->id]);
    $addon = Addon::factory()->for($mod)->for($owner, 'owner')->published()->withVersions(1)->create();
    $collaboratorNames = [
        'Lua',
        'AuroraBorealisModdingCollective',
        'CinderfallTheQuartermasterOfSPT',
        'DovetailLogisticsAndAmmoBalance',
        'EmberglowRaidTimerEnthusiast',
        'FjordlandsCustomTradersWorkshop',
    ];

    // Usernames are unique, so the addon's team gets its own users.
    foreach (['mod' => $mod, 'addon' => $addon] as $type => $subject) {
        $suffix = $type === 'addon' ? '2' : '';
        $subject->addCollaborator(User::factory()->create(['name' => 'Ricky'.$suffix]), CollaboratorPermission::applicableTo($subject));

        foreach (['Mira', 'Bramblethorn_TarkovTweaks_2026'] as $name) {
            $subject->addCollaborator(User::factory()->create(['name' => $name.$suffix]), CollaboratorPermission::maintainerPreset($subject));
        }

        foreach ($collaboratorNames as $name) {
            $subject->addCollaborator(User::factory()->create(['name' => $name.$suffix]), CollaboratorPermission::collaboratorPreset());
        }
    }

    $this->actingAs($owner);
    $urls = [
        'mod' => route('mod.show', [$mod->id, $mod->slug]),
        'addon' => route('addon.show', [$addon->id, $addon->slug]),
    ];

    foreach ($urls as $type => $url) {
        visit($url)->on()->desktop()->screenshotElement('[data-test="details-panel"]', "public-details-{$type}-desktop");
        visit($url)->on()->mobile()->resize(360, 800)->screenshotElement('[data-test="details-panel"]', "public-details-{$type}-mobile");
    }
})->skip(! env('CAPTURE_COLLABORATORS', false), $skip);

it('captures the accept page', function (): void {
    $team = collaboratorsLookTeam();
    $this->actingAs($team['invitee']);
    $url = route('collaborator-invitations.show', $team['invitation']->id);

    visit($url)->on()->desktop()->waitForText($team['mod']->name)->screenshot(true, 'collaborators-accept-desktop');
    visit($url)->on()->mobile()->resize(360, 800)->waitForText($team['mod']->name)->screenshot(true, 'collaborators-accept-mobile');
})->skip(! env('CAPTURE_COLLABORATORS', false), $skip);
