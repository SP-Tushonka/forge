<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Models\Addon;
use App\Models\AddonCountryDailyDownload;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function (): void {
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-09-18 12:00:00', 'UTC'));
    $this->owner = User::factory()->create();
    $this->addon = Addon::factory()->create(['owner_id' => $this->owner->id, 'published_at' => now()->subMonth()]);
    $this->url = route('addon.stats', ['addonId' => $this->addon->id, 'slug' => $this->addon->slug]);
});

it('shows the stats page to the owner', function (): void {
    $this->actingAs($this->owner)->get($this->url)
        ->assertOk()
        ->assertSee('Downloads per version')
        ->assertSee('Top countries (downloads)');
});

it('shows the stats page to maintainers and staff administrators', function (): void {
    $author = User::factory()->create();
    $this->addon->addCollaborator($author);

    $this->actingAs($author)->get($this->url)->assertOk();
    $this->actingAs(User::factory()->admin()->create())->get($this->url)->assertOk();
});

it('forbids moderators and unrelated users', function (): void {
    $this->actingAs(User::factory()->moderator()->create())->get($this->url)->assertForbidden();
    $this->actingAs(User::factory()->create())->get($this->url)->assertForbidden();
});

it('sends guests to the login page', function (): void {
    $this->get($this->url)->assertRedirect(route('login'));
});

it("still shows stats for the owner's unpublished and disabled addons", function (): void {
    $unpublished = Addon::factory()->unpublished()->create(['owner_id' => $this->owner->id]);
    $disabled = Addon::factory()->disabled()->create(['owner_id' => $this->owner->id]);

    $this->actingAs($this->owner)->get(route('addon.stats', ['addonId' => $unpublished->id, 'slug' => $unpublished->slug]))->assertOk();
    $this->actingAs($this->owner)->get(route('addon.stats', ['addonId' => $disabled->id, 'slug' => $disabled->slug]))->assertOk();
});

it('redirects to the canonical slug', function (): void {
    $this->actingAs($this->owner)
        ->get(route('addon.stats', ['addonId' => $this->addon->id, 'slug' => 'wrong-slug']))
        ->assertRedirect($this->url);
});

it('never names a country below the threshold', function (): void {
    AddonCountryDailyDownload::factory()->create(['addon_id' => $this->addon->id, 'date' => '2026-09-17', 'country_code' => 'DE', 'downloads' => 50]);
    AddonCountryDailyDownload::factory()->create(['addon_id' => $this->addon->id, 'date' => '2026-09-17', 'country_code' => 'IS', 'downloads' => 3]);

    $this->actingAs($this->owner)->get($this->url)
        ->assertSee('Germany')
        ->assertSee('Other (1 country)')
        ->assertDontSee('Iceland');
});

it('reads the range from the URL and keeps a 7-day range daily', function (): void {
    Livewire::withQueryParams(['days' => '90', 'grain' => 'weekly'])
        ->actingAs($this->owner)
        ->test('pages::addon.stats', ['addonId' => $this->addon->id, 'slug' => $this->addon->slug])
        ->assertSet('days', '90')
        ->assertSet('grain', 'weekly')
        ->set('days', '7')
        ->assertSet('grain', 'daily');
});

it('renders the range controls inside the component so they bind', function (): void {
    Livewire::actingAs($this->owner)
        ->test('pages::addon.stats', ['addonId' => $this->addon->id, 'slug' => $this->addon->slug])
        ->assertSeeHtml('wire:model.live="days"')
        ->assertSeeHtml('wire:model.live="grain"');
});

it('explains the flat start of the chart before collection began', function (): void {
    $this->actingAs($this->owner)->get($this->url)
        ->assertSee('Days before that show as 0 because nothing was collected yet');
});

it('shows an empty state when there are no downloads', function (): void {
    $this->actingAs($this->owner)->get($this->url)->assertSee('No downloads in this period.');
});

it('denies a maintainer without ViewStats, also once the page is open', function (): void {
    $maintainer = User::factory()->create();
    $this->addon->addCollaborator($maintainer, [CollaboratorPermission::ViewStats]);
    $page = Livewire::actingAs($maintainer)->test('pages::addon.stats', ['addonId' => $this->addon->id, 'slug' => $this->addon->slug])->assertOk();

    $this->addon->addCollaborator($maintainer, [CollaboratorPermission::EditDetails]);

    $page->set('days', '90')->assertForbidden();
    $this->actingAs($maintainer)->get($this->url)->assertForbidden();
});

it('leaves out the mod-only sections', function (): void {
    $this->actingAs($this->owner)->get($this->url)
        ->assertDontSee('Downloads per SPT version')
        ->assertDontSee('depend on this one')
        ->assertDontSee('Open issues');
});
