<?php

declare(strict_types=1);

use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\SptVersion;
use App\Services\SptVersionService;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->withoutDefer();
});

/**
 * Create a published mod whose latest version has one build per given SPT constraint, with SPT versions resolved.
 *
 * @param  list<string>  $constraints
 */
function showModWithBuilds(array $constraints): Mod
{
    $mod = Mod::factory()->create(['disabled' => false, 'published_at' => now()->subDay()]);

    $version = ModVersion::factory()->recycle($mod)->create([
        'version' => '1.0.0',
        'spt_version_constraint' => $constraints[0],
        'disabled' => false,
        'published_at' => now()->subDay(),
    ]);

    foreach (array_slice($constraints, 1) as $constraint) {
        ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => $constraint]);
    }

    resolve(SptVersionService::class)->resolve($version);

    return $mod;
}

function showBuildsPage(Mod $mod): Testable
{
    return Livewire::test('pages::mod.show', ['modId' => $mod->id, 'slug' => $mod->slug]);
}

describe('mod page builds', function (): void {
    it('keeps the single-build download button unchanged', function (): void {
        SptVersion::factory()->create(['version' => '4.0.13']);
        $mod = showModWithBuilds(['~4.0.0']);
        $build = $mod->latestVersion->builds()->sole();

        showBuildsPage($mod)
            ->assertSee('Download Latest Version')
            ->assertSee('(1.0.0)')
            ->assertSee($build->downloadUrl())
            ->assertDontSee('choose your SPT version')
            ->assertDontSee('Choose your SPT version');
    });

    it('renders the build menu with one row per visible build, newest SPT first', function (): void {
        SptVersion::factory()->create(['version' => '4.0.13']);
        SptVersion::factory()->create(['version' => '3.11.4']);
        $mod = showModWithBuilds(['~3.11.0', '~4.0.0', '~9.9.0']);
        $hidden = $mod->latestVersion->builds()->where('spt_version_constraint', '~9.9.0')->sole();

        showBuildsPage($mod)
            ->assertSee('Download Latest Version')
            ->assertSee('Choose from 2 builds')
            ->assertSee('Choose your SPT version')
            ->assertSee('last used')
            ->assertSeeInOrder(['Choose your SPT version', 'SPT 4.0.13', 'SPT 3.11.4'])
            ->assertDontSee($hidden->downloadUrl());
    });

    it('shows one header badge per build', function (): void {
        SptVersion::factory()->create(['version' => '4.0.13']);
        SptVersion::factory()->create(['version' => '3.11.4']);
        $mod = showModWithBuilds(['~4.0.0', '~3.11.0']);

        showBuildsPage($mod)
            ->assertSeeInOrder(['SPT 4.0.13 Compatible', 'SPT 3.11.4 Compatible']);
    });

    it('lists VirusTotal results per build', function (): void {
        SptVersion::factory()->create(['version' => '4.0.13']);
        SptVersion::factory()->create(['version' => '3.11.4']);
        $mod = showModWithBuilds(['~4.0.0', '~3.11.0']);

        $builds = $mod->latestVersion->builds()->get()->keyBy('spt_version_constraint');
        $builds['~4.0.0']->virusTotalLinks()->delete();
        $builds['~3.11.0']->virusTotalLinks()->delete();
        $builds['~4.0.0']->virusTotalLinks()->create(['url' => 'https://www.virustotal.com/gui/file/aaa111', 'label' => '']);
        $builds['~3.11.0']->virusTotalLinks()->create(['url' => 'https://www.virustotal.com/gui/file/bbb222', 'label' => '']);

        showBuildsPage($mod)
            ->assertSeeInOrder(['Latest Version VirusTotal Results', 'SPT 4.0.13', 'virustotal.com/gui/file/aaa111', 'SPT 3.11.4', 'virustotal.com/gui/file/bbb222']);
    });
});
