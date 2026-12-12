<?php

declare(strict_types=1);

use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\SptVersion;
use App\Services\SptVersionService;

beforeEach(function (): void {
    config()->set('honeypot.enabled', false);
});

function modWithTwoBuilds(): Mod
{
    SptVersion::factory()->create(['version' => '4.0.13']);
    SptVersion::factory()->create(['version' => '3.11.4']);

    $mod = Mod::factory()->create(['disabled' => false, 'published_at' => now()->subDay()]);
    $version = ModVersion::factory()->recycle($mod)->create([
        'version' => '1.0.0',
        'spt_version_constraint' => '~4.0.0',
        'disabled' => false,
        'published_at' => now()->subDay(),
    ]);
    $version->builds()->sole()->update(['content_length' => 2 * 1048576]);
    ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => '~3.11.0', 'content_length' => 5 * 1048576]);

    resolve(SptVersionService::class)->resolve($version);

    return $mod;
}

it('remembers the SPT version a player picked from the download menu', function (): void {
    $mod = modWithTwoBuilds();
    $olderBuild = $mod->latestVersion->builds()->where('spt_version_constraint', '~3.11.0')->sole();
    $newerBuild = $mod->latestVersion->builds()->where('spt_version_constraint', '~4.0.0')->sole();
    $row = fn (ModVersionBuild $build): string => '#download-show-desktop-build-'.$build->id.'-row';
    $lastUsedShown = fn (ModVersionBuild $build): string => 'document.querySelector("'.$row($build).' [x-show]").offsetParent !== null';

    $page = visit(route('mod.show', [$mod->id, $mod->slug]))->on()->desktop()->resize(1440, 900);

    $page->click('#download-show-desktop-menu button[aria-haspopup]')
        ->assertSee('Choose your SPT version')
        ->assertVisible($row($newerBuild))
        ->assertVisible($row($olderBuild))
        ->click($row($olderBuild))
        ->waitForText('Version 1.0.0')
        ->assertSeeIn('dialog[open]', 'SPT 3.11.4')
        ->assertSeeIn('dialog[open]', '5.00 MB');

    $page->refresh()->click('#download-show-desktop-menu button[aria-haspopup]')->assertVisible($row($olderBuild));

    expect($page->script($lastUsedShown($olderBuild)))->toBeTrue()
        ->and($page->script($lastUsedShown($newerBuild)))->toBeFalse();
});
