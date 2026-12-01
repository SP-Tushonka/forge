<?php

declare(strict_types=1);

use App\Models\Addon;
use App\Models\Emoji;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\SptVersion;
use App\Models\User;
use App\Services\ReactionSummaryService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->withoutDefer();

    $this->owner = User::factory()->create();
    $this->mod = Mod::factory()->addonsEnabled()->create(['disabled' => false, 'published_at' => now()->subHour()]);

    // A matching constraint survives the pivot re-resolution that any later SptVersion triggers.
    $sptVersion = SptVersion::factory()->create();
    ModVersion::factory()->for($this->mod)->create([
        'disabled' => false,
        'published_at' => now()->subHour(),
        'spt_version_constraint' => $sptVersion->version,
    ]);

    $this->heart = Emoji::query()->where('shortcode', 'heart')->sole();
});

/**
 * Addons that are publicly visible under the mod from beforeEach.
 *
 * @return Collection<int, Addon>
 */
function cardAddons(Mod $mod, User $owner, int $count = 1): Collection
{
    return Addon::factory()
        ->count($count)
        ->hasVersions(1, ['published_at' => now()->subHour(), 'disabled' => false])
        ->create(['mod_id' => $mod->id, 'owner_id' => $owner->id, 'disabled' => false, 'published_at' => now()->subHour()]);
}

function addonCardTab(string $tab, Mod $mod, User $owner): Testable
{
    return $tab === 'mod.show.addons-tab'
        ? Livewire::withoutLazyLoading()->test($tab, ['modId' => $mod->id])
        : Livewire::withoutLazyLoading()->test($tab, ['userId' => $owner->id]);
}

function reactToAddon(Addon $addon, Emoji $emoji, int $times = 1): void
{
    foreach (User::factory()->count($times)->create() as $reactor) {
        $addon->reactions()->create(['user_id' => $reactor->id, 'emoji_id' => $emoji->id]);
    }
}

describe('addon card counts', function (): void {
    it('shows the endorsement count and the reaction summary for its own addon only', function (string $tab): void {
        [$reacted, $quiet] = cardAddons($this->mod, $this->owner, 2);
        Addon::query()->whereKey($reacted->id)->update(['endorsements_count' => 7]);
        reactToAddon($reacted, $this->heart, 3);

        addonCardTab($tab, $this->mod, $this->owner)
            ->assertSee('reaction-summary-'.$reacted->id, false)
            ->assertDontSee('reaction-summary-'.$quiet->id, false)
            ->assertSeeHtml('title="7 Endorsements"')
            ->assertSeeHtml('title="0 Endorsements"');
    })->with(['mod addons tab' => 'mod.show.addons-tab', 'profile addons tab' => 'user.show.addons-tab']);

    it('shows no reaction summary when the addon has no reactions', function (string $tab): void {
        $addon = cardAddons($this->mod, $this->owner)->sole();

        addonCardTab($tab, $this->mod, $this->owner)
            ->assertSee($addon->name)
            ->assertDontSee('reaction-summary-'.$addon->id, false);
    })->with(['mod addons tab' => 'mod.show.addons-tab', 'profile addons tab' => 'user.show.addons-tab']);

    it('does not summarise an emoji restricted from mod reactions', function (string $tab): void {
        $addon = cardAddons($this->mod, $this->owner)->sole();
        reactToAddon($addon, $this->heart, 2);

        addonCardTab($tab, $this->mod, $this->owner)->assertSee('reaction-summary-'.$addon->id, false);

        Emoji::query()->whereKey($this->heart->id)->update(['allow_mod_reactions' => false]);
        resolve(ReactionSummaryService::class)->forgetWhitelist();

        addonCardTab($tab, $this->mod, $this->owner)->assertDontSee('reaction-summary-'.$addon->id, false);
    })->with(['mod addons tab' => 'mod.show.addons-tab', 'profile addons tab' => 'user.show.addons-tab']);

    it('adds a bounded number of reaction queries for a page of addons', function (string $tab): void {
        $addons = cardAddons($this->mod, $this->owner, 10);

        foreach ($addons as $addon) {
            reactToAddon($addon, $this->heart);
        }

        addonCardTab($tab, $this->mod, $this->owner);

        DB::enableQueryLog();
        DB::flushQueryLog();

        addonCardTab($tab, $this->mod, $this->owner)->assertSee('reaction-summary-'.$addons->first()->id, false);

        $reactionQueries = collect(DB::getQueryLog())
            ->filter(fn (array $entry): bool => str_contains((string) $entry['query'], '"reactions"')
                || str_contains((string) $entry['query'], '`reactions`'))
            ->count();

        expect($reactionQueries)->toBeLessThanOrEqual(3);
    })->with(['mod addons tab' => 'mod.show.addons-tab', 'profile addons tab' => 'user.show.addons-tab']);
});
