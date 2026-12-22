<?php

declare(strict_types=1);

use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\SptVersion;
use App\Models\User;

beforeEach(function (): void {
    config()->set('honeypot.enabled', false);

    SptVersion::factory()->create(['version' => '1.0.0']);

    foreach (['Fresh Update Mod' => now()->subDays(2), 'Stale Update Mod' => now()->subDays(60)] as $name => $builtAt) {
        $mod = Mod::factory()->create(['name' => $name, 'disabled' => false, 'published_at' => now()->subYear()]);
        ModVersion::factory()->recycle($mod)->create([
            'spt_version_constraint' => '1.0.0',
            'disabled' => false,
            'published_at' => now()->subYear(),
            'created_at' => $builtAt,
        ]);
    }

    $this->actingAs(User::factory()->create(['timezone' => 'UTC']));
});

it('narrows the listing with a preset on PC', function (): void {
    visit(route('mods'))->on()->desktop()
        ->waitForText('Stale Update Mod')
        ->click('@updated-filter-button')
        ->click('[data-test="updated-filter-menu"] a[href="#7d"]')
        ->waitForText('Updated: last 7 days')
        ->assertSee('Fresh Update Mod')
        ->assertDontSee('Stale Update Mod')
        ->assertNoJavaScriptErrors()
        ->screenshot(false, 'updated-filter-desktop');
});

it('applies a custom range on a phone', function (int $width, int $height): void {
    $from = now()->subDays(10);
    $fitsViewport = 'document.documentElement.scrollWidth <= window.innerWidth';
    $menuShown = <<<'JS'
        (() => {
            const menu = document.querySelector('[data-test="updated-filter-menu"]');
            const r = menu.getBoundingClientRect();
            const trigger = document.querySelector('[data-test="updated-filter-button"]').getBoundingClientRect();
            return getComputedStyle(menu).display !== 'none' && r.width > 0 && r.left >= 0 && r.right <= innerWidth
                && r.top >= trigger.bottom;
        })()
        JS;

    $page = visit(route('mods'))->on()->mobile()->resize($width, $height)->waitForText('Stale Update Mod');

    expect($page->script($fitsViewport))->toBeTrue();

    $page->click('@updated-filter-button')->wait(0.3);

    expect($page->script($fitsViewport))->toBeTrue()
        ->and($page->script($menuShown))->toBeTrue();

    $page->screenshot(false, "updated-filter-mobile-{$width}-open")
        ->fill('@updated-from', $from->toDateString())
        ->fill('@updated-to', now()->toDateString());

    expect($page->script($menuShown))->toBeTrue();

    $page->click('@updated-apply')
        ->waitForText(sprintf('Updated: %s to %s', $from->format('j M Y'), now()->format('j M Y')))
        ->assertSee('Fresh Update Mod')
        ->assertDontSee('Stale Update Mod')
        ->assertNoJavaScriptErrors()
        ->screenshot(false, "updated-filter-mobile-{$width}-after");
})->with([[360, 740], [390, 844]]);
