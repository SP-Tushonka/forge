<?php

declare(strict_types=1);

// THROWAWAY: renders the proposed "Verify license & republish" warning for sign-off. Delete after review.

use App\Models\License;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\SptVersion;
use App\Models\User;

it('renders the license recheck mockup', function (): void {
    config()->set('honeypot.enabled', false);

    $owner = User::factory()->create();
    $this->actingAs($owner);

    $license = License::query()->firstOrCreate(['name' => License::CUSTOM_NAME], ['link' => '']);
    SptVersion::factory()->create(['version' => '1.0.0']);

    // A version-less mod renders the callout's real actions slot (the "Create Version" button) to borrow its markup.
    $donor = Mod::factory()->create(['owner_id' => $owner->id, 'published_at' => null, 'disabled' => false]);
    $actions = visit(route('mod.show', [$donor->id, $donor->slug]))->on()->desktop()
        ->script('document.querySelector(\'[data-flux-callout] [data-slot="actions"]\').outerHTML');

    $mod = Mod::factory()->create([
        'owner_id' => $owner->id,
        'license_id' => $license->id,
        'name' => 'Integrated Configuration Manager',
        'published_at' => null,
        'disabled' => false,
    ]);
    ModVersion::factory()->recycle($mod)->create([
        'version' => '1.2.0',
        'spt_version_constraint' => '1.0.0',
        'published_at' => now()->subDay(),
        'disabled' => false,
    ]);

    $message = 'This mod was unpublished because its LICENSE.md could not be verified. Make sure every linked '
        .'repository has a non-empty LICENSE.md at its root on the main or master branch, then press Verify license & republish.';

    $inject = sprintf(<<<'JS'
        (() => {
            const callout = document.querySelector('[data-flux-callout]');
            callout.querySelectorAll('[data-slot="text"] > div').forEach((line) => {
                if (line.textContent.includes('This mod is unpublished')) line.textContent = %s;
            });
            callout.querySelectorAll('[data-slot="actions"]').forEach((slot) => slot.remove());
            const content = callout.querySelector('[data-slot="content"]');
            content.insertAdjacentHTML('afterend', %s);
            const button = callout.querySelector('[data-slot="actions"] a, [data-slot="actions"] button');
            button.removeAttribute('href');
            button.innerHTML = button.innerHTML.replace('Create Version', 'Verify license &amp; republish');
        })()
        JS, json_encode($message), json_encode($actions));

    $url = route('mod.show', [$mod->id, $mod->slug]);

    $page = visit($url)->on()->desktop()->resize(1280, 900);
    $page->script($inject);
    $page->screenshot(false, 'license-recheck-desktop');

    $page = visit($url)->on()->mobile()->resize(390, 844);
    $page->script($inject);
    $page->screenshot(false, 'license-recheck-mobile');

    expect(true)->toBeTrue();
});
