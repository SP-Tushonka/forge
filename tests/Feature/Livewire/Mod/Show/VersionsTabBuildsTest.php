<?php

declare(strict_types=1);

use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\SptVersion;
use App\Models\User;
use App\Services\SptVersionService;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->withoutDefer();
});

/**
 * Create a version of the mod whose builds each take one of the given SPT constraints, with SPT versions resolved.
 *
 * @param  list<string>  $constraints
 */
function versionWithBuilds(Mod $mod, array $constraints, string $number = '1.0.0'): ModVersion
{
    $version = ModVersion::factory()->recycle($mod)->create([
        'version' => $number,
        'spt_version_constraint' => $constraints[0],
    ]);

    foreach (array_slice($constraints, 1) as $constraint) {
        ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => $constraint]);
    }

    resolve(SptVersionService::class)->resolve($version);

    return $version->fresh();
}

describe('versions tab builds', function (): void {
    it('shows a single-build version to players exactly as today', function (): void {
        SptVersion::factory()->create(['version' => '4.0.13']);
        $mod = Mod::factory()->create();
        $version = versionWithBuilds($mod, ['~4.0.0']);
        $build = $version->builds()->sole();
        $build->update(['content_length' => 3 * 1048576]);

        Livewire::withoutLazyLoading()
            ->test('mod.show.versions-tab', ['modId' => $mod->id])
            ->assertSee('Version 1.0.0')
            ->assertSee('3.00 MB')
            ->assertSee($build->fresh()->downloadUrl())
            ->assertDontSee('SPT version')
            ->assertDontSee('Add Build');
    });

    it('shows a builds table to players for versions with two or more builds', function (): void {
        SptVersion::factory()->create(['version' => '4.0.13']);
        SptVersion::factory()->create(['version' => '3.11.4']);
        $mod = Mod::factory()->create();
        $version = versionWithBuilds($mod, ['~4.0.0', '~3.11.0']);
        $version->builds()->first()->update(['content_length' => 2 * 1048576, 'downloads' => 11800]);
        $version->builds()->get()->last()->update(['content_length' => 5 * 1048576, 'downloads' => 557]);

        Livewire::withoutLazyLoading()
            ->test('mod.show.versions-tab', ['modId' => $mod->id])
            ->assertSeeInOrder(['SPT 4.0.13', 'SPT 3.11.4'])
            ->assertSee('2 builds')
            ->assertSee('2.00 MB')
            ->assertSee('5.00 MB')
            ->assertSee('Exactly 11800')
            ->assertSee('Exactly 557')
            ->assertSee('Download')
            ->assertDontSee('Add Build');
    });

    it('always shows the builds table with Add Build to the version team', function (): void {
        SptVersion::factory()->create(['version' => '4.0.13']);
        $owner = User::factory()->withMfa()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        versionWithBuilds($mod, ['~4.0.0']);

        Livewire::withoutLazyLoading()
            ->actingAs($owner)
            ->test('mod.show.versions-tab', ['modId' => $mod->id])
            ->assertSee('SPT version')
            ->assertSee('1 build')
            ->assertSee('Add Build');
    });

    it('shows staff the disabled row labelled Disabled and hides it from players', function (): void {
        SptVersion::factory()->create(['version' => '4.0.13']);
        SptVersion::factory()->create(['version' => '3.11.4']);
        $mod = Mod::factory()->create();
        $version = versionWithBuilds($mod, ['~4.0.0', '~3.11.0']);
        $version->builds()->get()->last()->update(['disabled' => true]);

        Livewire::withoutLazyLoading()
            ->test('mod.show.versions-tab', ['modId' => $mod->id])
            ->assertSee('SPT 4.0.13')
            ->assertDontSee('SPT 3.11.4')
            ->assertDontSee('Disabled')
            ->assertDontSee('SPT version');

        Livewire::withoutLazyLoading()
            ->actingAs(User::factory()->moderator()->create())
            ->test('mod.show.versions-tab', ['modId' => $mod->id])
            ->assertSee('SPT 3.11.4')
            ->assertSee('Disabled');
    });

    it('shows players only the released build when the first build targets an unreleased SPT', function (): void {
        SptVersion::factory()->unpublished()->create(['version' => '5.0.0']);
        SptVersion::factory()->create(['version' => '4.0.13']);
        $mod = Mod::factory()->create();
        versionWithBuilds($mod, ['~5.0.0', '~4.0.0']);

        Livewire::withoutLazyLoading()
            ->test('mod.show.versions-tab', ['modId' => $mod->id])
            ->assertSee('SPT 4.0.13')
            ->assertDontSee('SPT 5.0.0')
            ->assertDontSee('SPT version');

        Livewire::withoutLazyLoading()
            ->actingAs(User::factory()->admin()->create())
            ->test('mod.show.versions-tab', ['modId' => $mod->id])
            ->assertSeeInOrder(['SPT 5.0.0', 'SPT 4.0.13']);
    });

    it('offers the team a download for a held build', function (string $role): void {
        SptVersion::factory()->create(['version' => '4.0.13']);
        SptVersion::factory()->create(['version' => '4.1.0']);
        $mod = Mod::factory()->create(['owner_id' => User::factory()->withMfa()->create()->id]);
        $version = versionWithBuilds($mod, ['~4.0.0', '~4.1.0']);
        $held = $version->builds()->get()->last();
        $held->updateQuietly(['held_at' => now()]);
        $url = $held->fresh()->downloadUrl();
        $collaborator = User::factory()->create();
        $mod->addCollaborator($collaborator, []);

        Livewire::withoutLazyLoading()
            ->test('mod.show.versions-tab', ['modId' => $mod->id])
            ->assertDontSee($url)
            ->assertDontSee('Trying again within the hour.');

        Livewire::withoutLazyLoading()
            ->actingAs(match ($role) {
                'owner' => $mod->owner,
                'collaborator' => $collaborator,
                'moderator' => User::factory()->moderator()->create(),
            })
            ->test('mod.show.versions-tab', ['modId' => $mod->id])
            ->assertSee($url)
            ->assertSee('Trying again within the hour.')
            ->assertDontSeeHtml('text-gray-500">hidden</span>');
    })->with(['owner', 'collaborator', 'moderator']);

    it('offers a collaborator the only build of a version while it is held', function (): void {
        SptVersion::factory()->create(['version' => '4.0.13']);
        $mod = Mod::factory()->create();
        $version = versionWithBuilds($mod, ['~4.0.0']);
        $build = $version->builds()->sole();
        $build->updateQuietly(['held_at' => now()]);
        // Every build held holds the version too, which PublishedScope hides from everyone but the team.
        $version->updateQuietly(['held_at' => now()]);
        $user = User::factory()->create();
        $mod->addCollaborator($user, []);

        Livewire::withoutLazyLoading()
            ->actingAs($user)
            ->test('mod.show.versions-tab', ['modId' => $mod->id])
            ->assertSee($build->fresh()->downloadUrl())
            ->assertSee('Trying again within the hour.')
            ->assertDontSee('SPT version');
    });

    it('refreshes after mod-builds-updated', function (): void {
        SptVersion::factory()->create(['version' => '4.0.13']);
        SptVersion::factory()->create(['version' => '3.11.4']);
        $mod = Mod::factory()->create();
        $version = versionWithBuilds($mod, ['~4.0.0', '~3.11.0']);

        $component = Livewire::withoutLazyLoading()
            ->test('mod.show.versions-tab', ['modId' => $mod->id])
            ->assertSee('2 builds');

        $version->builds()->get()->last()->update(['disabled' => true]);

        $component->dispatch('mod-builds-updated')
            ->assertDontSee('SPT 3.11.4')
            ->assertDontSee('2 builds');
    });
});
