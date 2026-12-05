<?php

declare(strict_types=1);

use App\Models\Addon;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\SptVersion;
use App\Models\User;

beforeEach(function (): void {
    config()->set('honeypot.enabled', false);
});

/**
 * Left edge and width of every visible top-level page-width container, deduplicated. Containers nested inside another
 * (a filter panel inside a card) follow their card, not the page.
 *
 * @return list<string>
 */
function pageColumns(mixed $page): array
{
    return $page->script(<<<'JS'
        (() => [...new Set([...document.querySelectorAll('.max-w-page')]
            .filter((el) => el.offsetParent !== null && !el.parentElement.closest('.max-w-page'))
            .map((el) => { const r = el.getBoundingClientRect(); return `${Math.round(r.left)}/${Math.round(r.width)}`; }))])()
        JS);
}

/** Distance from the bar above <main> (the page title bar, or the nav on pages without one) to the given element. */
function gapUnderBar(mixed $page, string $selector): int
{
    return (int) round($page->script(<<<JS
        (() => document.querySelector('{$selector}').getBoundingClientRect().top
            - document.getElementById('main-content').previousElementSibling.getBoundingClientRect().bottom)()
        JS));
}

it('lines every page-width container up on one 1536px column at 1920px', function (string $route, ?string $role): void {
    if ($role === 'admin') {
        $this->actingAs(User::factory()->admin()->create());
    }

    $page = visit(route($route))->on()->desktop()->resize(1920, 1080);
    $left = intdiv($page->script('document.documentElement.clientWidth') - 1536, 2);

    expect(pageColumns($page))->toBe([$left.'/1536'])
        ->and($page->script("document.querySelectorAll('.max-w-page').length"))->toBeGreaterThanOrEqual(3)
        ->and($page->script("document.querySelector('#main-content .max-w-page') !== null"))->toBeTrue();
})->with([
    'public page' => ['mods', null],
    'full-width admin page' => ['admin.staff-tools', 'admin'],
]);

it('puts the page content 24px under the title bar from 640px up', function (string $kind): void {
    if ($kind === 'form page') {
        $this->actingAs(User::factory()->create());
        $url = route('list.create');
    } elseif ($kind === 'guidelines page') {
        $this->actingAs(User::factory()->withMfa()->create());
        $url = route('mod.guidelines');
    } elseif ($kind === 'addon page') {
        $addon = Addon::factory()->for(modWithIssues())->published()->withVersions(1)->create();
        $url = route('addon.show', [$addon->id, $addon->slug]);
    } else {
        $mod = modWithIssues();
        $url = route('mod.show', [$mod->id, $mod->slug]);
    }

    $page = visit($url)->on()->desktop()->resize(1280, 900);
    $container = $kind === 'guidelines page' ? 'main .max-w-4xl' : 'main .max-w-page';

    // The container's first child, not the container: its own top padding sits inside its box.
    expect(gapUnderBar($page, $container.' > *'))->toBe(24);
})->with(['mod page', 'addon page', 'form page', 'guidelines page']);

it('puts a warning callout 24px under the title bar at every width', function (string $kind, int $width): void {
    $owner = User::factory()->create(['timezone' => $kind === 'timezone warning' ? null : 'UTC']);
    $this->actingAs($owner);

    if ($kind === 'timezone warning') {
        $url = route('dashboard');
    } elseif ($kind === 'addon warning') {
        $addon = Addon::factory()->for(modWithIssues())->for($owner, 'owner')->create(['published_at' => null, 'disabled' => false]);
        $url = route('addon.show', [$addon->id, $addon->slug]);
    } else {
        $mod = modWithIssues(['owner_id' => $owner->id, 'published_at' => null]);
        $url = route('mod.show', [$mod->id, $mod->slug]);
    }

    $page = visit($url)->on()->desktop()->resize($width, 900);

    expect(gapUnderBar($page, '[data-flux-callout]'))->toBe(24);
})->with(['mod warning', 'addon warning', 'timezone warning'])->with([390, 614, 1280]);

it('keeps the first card 24px below a visibility warning at every width', function (string $kind, int $width): void {
    $owner = User::factory()->create(['timezone' => 'UTC']);
    $this->actingAs($owner);

    if ($kind === 'addon warning') {
        $addon = Addon::factory()->for(modWithIssues())->for($owner, 'owner')->create(['published_at' => null, 'disabled' => false]);
        $url = route('addon.show', [$addon->id, $addon->slug]);
    } else {
        $mod = modWithIssues(['owner_id' => $owner->id, 'published_at' => null]);
        $url = route('mod.show', [$mod->id, $mod->slug]);
    }

    $gap = visit($url)->on()->desktop()->resize($width, 900)->script(<<<'JS'
        (() => {
            const callout = document.querySelector('[data-flux-callout]');
            const grid = callout.closest('.max-w-page').nextElementSibling;
            return Math.round(grid.firstElementChild.getBoundingClientRect().top - callout.getBoundingClientRect().bottom);
        })()
        JS);

    expect($gap)->toBe(24);
})->with(['mod warning', 'addon warning'])->with([390, 614, 1280]);

it('keeps the profile cover flush against the navigation bar', function (): void {
    $user = modWithIssues()->owner;

    $page = visit(route('user.show', [$user->id, $user->slug]))->on()->desktop()->resize(1280, 900);

    expect(gapUnderBar($page, '[data-test="profile-cover"]'))->toBe(0);
});

it('shows the mods listing in 1, 2 or 3 columns by screen width', function (int $width, int $columns): void {
    SptVersion::factory()->create(['version' => '1.0.0']);
    $mods = Mod::factory()->count(3)->create(['disabled' => false, 'published_at' => now()->subHour()]);
    $mods->each(fn (Mod $mod) => ModVersion::factory()->recycle($mod)->create(['spt_version_constraint' => '1.0.0']));

    $tracks = visit(route('mods'))->on()->desktop()->resize($width, 900)->waitForText($mods->first()->name)
        ->assertPresent('@mod-grid')
        ->script("getComputedStyle(document.querySelector('[data-test=\"mod-grid\"]')).gridTemplateColumns.split(' ').length");

    expect($tracks)->toBe($columns);
})->with([
    'tablet' => [1023, 1],
    'small laptop' => [1024, 2],
    'just below 1536' => [1535, 2],
    'wide screen' => [1536, 3],
]);

it('stacks the staff card header on a phone', function (string $route, string $heading): void {
    $this->actingAs(User::factory()->moderator()->create());

    $fits = visit(route($route))->on()->mobile()->resize(390, 844)->script(<<<JS
        (() => {
            const title = document.getElementById('{$heading}');
            const card = title.closest('.overflow-hidden').getBoundingClientRect();
            const text = title.nextElementSibling.getBoundingClientRect();
            const controls = title.parentElement.nextElementSibling.getBoundingClientRect();
            return text.width >= 250 && controls.right <= card.right + 0.5;
        })()
        JS);

    expect($fits)->toBeTrue();
})->with([
    'report centre' => ['report-centre', 'reports'],
    'spam review' => ['spam-review', 'spam-review'],
]);

it('keeps the desktop New Conversation button inside the title bar', function (): void {
    $this->actingAs(User::factory()->create());

    $inside = visit(route('chat'))->on()->desktop()->resize(1280, 900)->script(<<<'JS'
        (() => {
            const bar = document.getElementById('main-content').previousElementSibling.getBoundingClientRect();
            const button = [...document.querySelectorAll('button')]
                .find((b) => b.offsetParent !== null && b.textContent.includes('New Conversation'))
                .getBoundingClientRect();
            return button.top >= bar.top && button.bottom <= bar.bottom;
        })()
        JS);

    expect($inside)->toBeTrue();
});

it('keeps the cards of a full-width admin page 16px apart', function (): void {
    $this->actingAs(User::factory()->moderator()->create());

    $gap = visit(route('moderation-actions'))->on()->desktop()->resize(1280, 900)->script(<<<'JS'
        (() => {
            const [first, second] = document.querySelector('#main-content .max-w-page > .space-y-4').children;
            return Math.round(second.getBoundingClientRect().top - first.getBoundingClientRect().bottom);
        })()
        JS);

    expect($gap)->toBe(16);
});
