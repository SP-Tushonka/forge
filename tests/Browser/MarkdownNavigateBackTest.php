<?php

declare(strict_types=1);

use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\SptVersion;

/**
 * Back/forward after wire:navigate restores a raw HTML snapshot of the page, which keeps the markup our scripts
 * generated but none of the event listeners they attached.
 */
beforeEach(function (): void {
    SptVersion::factory()->create(['version' => '3.9.0']);
});

function modWithDescription(string $description): Mod
{
    $mod = Mod::factory()->create(['description' => $description]);
    ModVersion::factory()->recycle($mod)->create(['spt_version_constraint' => '3.9.0']);

    return $mod;
}

it('switches markdown tabs on a mod page restored by the back button', function (): void {
    $mod = modWithDescription("## Tabs {.tabset}\n\n### First\n\nFirst panel body\n\n### Second\n\nSecond panel body\n\n{.endtabset}");

    visit($mod->detail_url)
        ->assertSee('First panel body')
        ->click('footer a[href$="/developers"]')
        ->assertPathIs('/developers')
        ->back()
        ->click('.user-markdown .tab-navigation .tab-link:nth-child(2)')
        ->assertSee('Second panel body')
        ->assertDontSee('First panel body')
        ->assertNoJavaScriptErrors();
});

it('plays a YouTube embed inline on a mod page restored by the back button', function (): void {
    $mod = modWithDescription('https://youtube.com/watch?v=88Cu_DiZ9YY');

    visit($mod->detail_url)
        ->assertPresent('.youtube-lite')
        ->click('footer a[href$="/developers"]')
        ->assertPathIs('/developers')
        ->back()
        ->click('.user-markdown .youtube-lite')
        ->assertPresent('.youtube-lite--active iframe')
        ->assertPathIs(route('mod.show', [$mod->id, $mod->slug], absolute: false));
});
