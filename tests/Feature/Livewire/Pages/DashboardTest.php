<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Models\Addon;
use App\Models\AddonDailyStat;
use App\Models\Mod;
use App\Models\ModDailyStat;
use App\Models\PublishingBlock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function (): void {
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-09-18 12:00:00', 'UTC'));
    $this->user = User::factory()->create();
});

describe('dashboard', function (): void {
    it('renders the dashboard page for authenticated users', function (): void {
        $this->actingAs(User::factory()->create())
            ->get('/dashboard')
            ->assertOk();
    });

    it('redirects guests from dashboard to login', function (): void {
        $this->get('/dashboard')->assertRedirect('/login');
    });
});

it('shows an empty state to users without mods', function (): void {
    $this->actingAs(User::factory()->withMfa()->create())->get(route('dashboard'))
        ->assertOk()
        ->assertSee('You have no mods yet')
        ->assertSee(route('mod.create'));
});

it("lists only the user's own and co-authored mods", function (): void {
    Mod::factory()->create(['owner_id' => $this->user->id, 'name' => 'Alpha Mod']);
    $coAuthored = Mod::factory()->create(['name' => 'Beta Mod']);
    $coAuthored->addCollaborator($this->user);
    Mod::factory()->create(['name' => 'Gamma Mod']);

    $this->actingAs($this->user)->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Alpha Mod')
        ->assertSee('Beta Mod')
        ->assertDontSee('Gamma Mod');
});

it('omits co-authored mods where the user cannot view stats', function (): void {
    $withStats = Mod::factory()->create(['name' => 'Beta Mod']);
    $withStats->addCollaborator($this->user, [CollaboratorPermission::ViewStats]);

    $withoutStats = Mod::factory()->create(['name' => 'Gamma Mod']);
    $withoutStats->addCollaborator($this->user, [CollaboratorPermission::EditDetails]);

    $this->actingAs($this->user)->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Beta Mod')
        ->assertDontSee('Gamma Mod');
});

it('sorts the table by the chosen column', function (): void {
    $alpha = Mod::factory()->create(['owner_id' => $this->user->id, 'name' => 'Alpha Mod']);
    $beta = Mod::factory()->create(['owner_id' => $this->user->id, 'name' => 'Beta Mod']);
    ModDailyStat::factory()->create(['mod_id' => $alpha->id, 'date' => '2026-09-17', 'downloads' => 5, 'views' => 90]);
    ModDailyStat::factory()->create(['mod_id' => $beta->id, 'date' => '2026-09-17', 'downloads' => 50, 'views' => 10]);

    Livewire::actingAs($this->user)
        ->test('pages::dashboard')
        ->assertSeeInOrder(['Beta Mod', 'Alpha Mod'])
        ->call('sort', 'views')
        ->assertSeeInOrder(['Alpha Mod', 'Beta Mod'])
        ->call('sort', 'views')
        ->assertSeeInOrder(['Beta Mod', 'Alpha Mod']);
});

it('renders the range controls inside the component so they bind', function (): void {
    Mod::factory()->create(['owner_id' => $this->user->id]);

    Livewire::actingAs($this->user)
        ->test('pages::dashboard')
        ->assertSeeHtml('wire:model.live="days"')
        ->assertSeeHtml('wire:model.live="grain"');
});

it('ignores unknown sort columns', function (): void {
    Livewire::actingAs($this->user)
        ->test('pages::dashboard')
        ->call('sort', 'password')
        ->assertSet('sortBy', 'downloads');
});

describe('addons', function (): void {
    it('shows no tabs to a user with only mods', function (): void {
        Mod::factory()->create(['owner_id' => $this->user->id]);

        Livewire::actingAs($this->user)->test('pages::dashboard')->assertDontSeeHtml('wire:model.live="tab"');
    });

    it('opens on addons without tabs for a user with only addons', function (): void {
        Addon::factory()->create(['owner_id' => $this->user->id, 'name' => 'Alpha Addon']);

        Livewire::actingAs($this->user)->test('pages::dashboard')
            ->assertSee('Alpha Addon')
            ->assertSee('all your addons')
            ->assertDontSee('You have no mods yet')
            ->assertDontSeeHtml('wire:model.live="tab"');
    });

    it('shows both tabs, on mods by default, to a user with both', function (): void {
        Mod::factory()->create(['owner_id' => $this->user->id, 'name' => 'Alpha Mod']);
        Addon::factory()->create(['owner_id' => $this->user->id, 'name' => 'Alpha Addon']);

        Livewire::actingAs($this->user)->test('pages::dashboard')
            ->assertSeeHtml('wire:model.live="tab"')
            ->assertSee('Alpha Mod')
            ->assertDontSee('Alpha Addon')
            ->set('tab', 'addons')
            ->assertSee('Alpha Addon')
            ->assertDontSee('all your mods');
    });

    it('opens addons from the URL and keeps range and sort', function (): void {
        Mod::factory()->create(['owner_id' => $this->user->id]);
        $few = Addon::factory()->create(['owner_id' => $this->user->id, 'name' => 'Zulu Addon']);
        $many = Addon::factory()->create(['owner_id' => $this->user->id, 'name' => 'Alpha Addon']);
        AddonDailyStat::factory()->create(['addon_id' => $few->id, 'date' => '2026-09-17', 'downloads' => 5]);
        AddonDailyStat::factory()->create(['addon_id' => $many->id, 'date' => '2026-09-17', 'downloads' => 50]);

        Livewire::withQueryParams(['tab' => 'addons', 'days' => '90', 'sortBy' => 'name'])
            ->actingAs($this->user)
            ->test('pages::dashboard')
            ->assertSeeInOrder(['Zulu Addon', 'Alpha Addon'])
            ->set('tab', 'mods')
            ->assertSet('days', '90')
            ->assertSet('sortBy', 'name');
    });

    it('falls back to a tab the user has', function (string $tab, bool $hasAddon): void {
        Mod::factory()->create(['owner_id' => $this->user->id, 'name' => 'Alpha Mod']);

        if ($hasAddon) {
            Addon::factory()->create(['owner_id' => $this->user->id]);
        }

        Livewire::withQueryParams(['tab' => $tab])
            ->actingAs($this->user)
            ->test('pages::dashboard')
            ->assertSet('tab', 'mods')
            ->assertSee('Alpha Mod');
    })->with([
        'addons without having any' => ['addons', false],
        'an unknown tab' => ['nonsense', true],
    ]);

    it('links addon rows to their stats and hides the name of a hidden parent mod', function (): void {
        $parent = Mod::factory()->disabled()->create(['name' => 'Secret Parent']);
        $addon = Addon::factory()->create(['owner_id' => $this->user->id, 'mod_id' => $parent->id]);

        Livewire::actingAs($this->user)->test('pages::dashboard')
            ->assertSeeHtml(route('addon.stats', ['addonId' => $addon->id, 'slug' => $addon->slug]))
            ->assertDontSee('Secret Parent');
    });
});

it('greys out the create button and says why', function (): void {
    $this->actingAs($this->user)->get(route('dashboard'))
        ->assertOk()
        ->assertSeeInOrder(['Create a mod', 'Your account must have MFA enabled to create a new mod.'])
        ->assertDontSee(route('mod.create'));
});

it('tells a blocked member on the dashboard instead of saying they have no mods', function (): void {
    PublishingBlock::factory()->create(['user_id' => $this->user->id]);

    $this->actingAs($this->user)->get(route('dashboard'))
        ->assertOk()
        ->assertSee("You're blocked from mods. Your Moderator chat has the details.")
        ->assertDontSee('You have no mods yet')
        ->assertDontSee("You're blocked from addons.");
});

it('still shows addon stats to a member blocked only from mods', function (): void {
    Mod::factory()->create(['owner_id' => $this->user->id, 'name' => 'Alpha Mod']);
    Addon::factory()->create(['owner_id' => $this->user->id, 'name' => 'Alpha Addon']);
    PublishingBlock::factory()->create(['user_id' => $this->user->id]);

    $this->actingAs($this->user)->get(route('dashboard'))
        ->assertOk()
        ->assertSee("You're blocked from mods. Your Moderator chat has the details.")
        ->assertSee('Alpha Addon')
        ->assertDontSee('Alpha Mod');
});
