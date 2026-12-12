<?php

declare(strict_types=1);

use App\Models\Emoji;
use App\Models\Mod;
use App\Models\ModUserDownload;
use App\Models\ModVersion;
use App\Models\SptVersion;
use App\Models\User;
use Illuminate\Support\Collection;

beforeEach(function (): void {
    config()->set('honeypot.enabled', false);

    SptVersion::factory()->create(['version' => '1.0.0']);

    $this->viewer = User::factory()->create(['timezone' => 'UTC']);
    $this->actingAs($this->viewer);
});

/**
 * @param  array<string, mixed>  $modAttributes
 */
function cardLayoutVersion(string $name, string $version, array $modAttributes = [], string $constraint = '1.0.0'): ModVersion
{
    $mod = Mod::factory()->create(['name' => $name, 'disabled' => false, 'published_at' => now()->subYear(), ...$modAttributes]);

    return ModVersion::factory()->recycle($mod)->create([
        'version' => $version,
        'spt_version_constraint' => $constraint,
        'disabled' => false,
        'published_at' => now()->subYear(),
        'created_at' => now()->subDays(200),
    ]);
}

/**
 * One mod per badge-row variant the card has to fit at every width. Legacy mods list only when the filter includes legacy.
 *
 * @return Collection<int, Mod>
 */
function modCardLayoutFixtures(User $viewer): Collection
{
    $versions = collect([
        cardLayoutVersion('Plain Layout Mod', '1.0.0'),
        $downloaded = cardLayoutVersion('Downloaded Layout Mod', '2.0.0'),
        $outdated = cardLayoutVersion('Outdated Layout Mod', '10.12.3-beta.12'),
        cardLayoutVersion('Legacy Layout Mod', '1.4.0', constraint: ''),
        cardLayoutVersion('Integrated Configuration Manager Extended Edition', '3.2.1', ['endorsements_count' => 1234, 'downloads' => 1234567]),
        $reacted = cardLayoutVersion('Reacted Layout Mod', '1.1.0'),
    ]);

    ModUserDownload::factory()->forVersion($downloaded)->for($viewer)->create();
    ModUserDownload::factory()->for($viewer)->create(['mod_id' => $outdated->mod_id, 'version' => '1.0.0']);

    $fire = Emoji::query()->where('shortcode', 'fire')->sole();
    User::factory()->count(3)->create()
        ->each(fn (User $user) => $reacted->mod->reactions()->create(['user_id' => $user->id, 'emoji_id' => $fire->id]));

    return $versions->map(fn (ModVersion $version): Mod => $version->mod);
}

it('keeps every card intact with the updated date at every width', function (int $width): void {
    modCardLayoutFixtures($this->viewer);

    $cards = visit(route('mods', ['versions' => ['1.0.0', 'legacy']]))->on()->desktop()->resize($width, 900)
        ->waitForText('Integrated Configuration Manager Extended Edition')
        ->script(<<<'JS'
            (() => [...document.querySelectorAll('[data-test="mod-grid"] .mod-list-component > a')].map((card) => {
                const box = card.getBoundingClientRect();
                const date = card.querySelector('[data-test^="mod-card-updated-"]');
                const overflowing = [...card.querySelectorAll('*')].filter((el) => {
                    if (el.getClientRects().length === 0) return false;
                    const r = el.getBoundingClientRect();
                    return r.left < box.left - 0.5 || r.right > box.right + 0.5;
                }).length;
                return { hasDate: date !== null && date.getClientRects().length > 0, overflowing };
            }))()
            JS);

    expect($cards)->toBe(array_fill(0, 6, ['hasDate' => true, 'overflowing' => 0]));
})->with([390, 1024, 1280, 1440, 1536, 1920]);

it('keeps the date popup on screen for the rightmost card', function (): void {
    modCardLayoutFixtures($this->viewer);

    $page = visit(route('mods', ['versions' => ['1.0.0', 'legacy']]))->on()->desktop()->resize(1920, 1080)
        ->waitForText('Integrated Configuration Manager Extended Edition')
        ->hover('[data-test="mod-grid"] > :nth-child(3) [data-test^="mod-card-updated-"]')
        ->wait(1);

    $popup = $page->script(<<<'JS'
        (() => {
            const panel = document.querySelector('[data-flux-tooltip-content]:popover-open');
            if (!panel) return null;
            const r = panel.getBoundingClientRect();
            return {
                text: panel.textContent.replace(/\s+/g, ' ').trim(),
                onScreen: r.left >= 0 && r.right <= innerWidth && r.bottom <= innerHeight,
            };
        })()
        JS);

    expect($popup)->not->toBeNull()
        ->and($popup['text'])->toContain(' uploaded')
        ->and($popup['onScreen'])->toBeTrue();
});
