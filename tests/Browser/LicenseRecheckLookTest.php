<?php

declare(strict_types=1);

use App\Models\License;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\SptVersion;
use App\Models\User;

/**
 * Sign-off captures for the "Verify license & republish" warning; these assert nothing about layout.
 */
beforeEach(function (): void {
    config()->set('honeypot.enabled', false);

    $this->owner = User::factory()->withMfa()->create();
    $this->actingAs($this->owner);

    SptVersion::factory()->create(['version' => '1.0.0']);
});

function licenseFlaggedMod(bool $withVersion): Mod
{
    $mod = Mod::factory()->create([
        'owner_id' => test()->owner->id,
        'license_id' => License::query()->firstOrCreate(['name' => License::CUSTOM_NAME], ['link' => ''])->id,
        'name' => 'Integrated Configuration Manager',
        'published_at' => null,
        'license_unpublished_at' => now()->subDay(),
        'disabled' => false,
    ]);

    if ($withVersion) {
        ModVersion::factory()->recycle($mod)->create([
            'version' => '1.2.0',
            'spt_version_constraint' => '1.0.0',
            'published_at' => now()->subDay(),
            'disabled' => false,
        ]);
    }

    return $mod;
}

it('captures the license warning with its button', function (): void {
    $mod = licenseFlaggedMod(withVersion: true);
    $url = route('mod.show', [$mod->id, $mod->slug]);

    visit($url)->on()->desktop()->resize(1280, 900)->assertPresent('@verify-license-button')
        ->screenshot(false, 'license-recheck-desktop');
    visit($url)->on()->mobile()->resize(390, 844)->assertPresent('@verify-license-button')
        ->screenshot(false, 'license-recheck-mobile');
    visit($url)->on()->desktop()->resize(614, 900)->assertPresent('@verify-license-button')
        ->screenshot(false, 'license-recheck-narrow');
});

it('captures both buttons on a flagged mod without versions', function (): void {
    $mod = licenseFlaggedMod(withVersion: false);

    visit(route('mod.show', [$mod->id, $mod->slug]))->on()->desktop()->resize(1280, 900)
        ->assertPresent('@verify-license-button')
        ->assertSee('Create Version')
        ->screenshot(false, 'license-recheck-both-desktop');
});
