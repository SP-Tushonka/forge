<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Models\Addon;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function (): void {
    Queue::fake();
    $this->owner = User::factory()->create();
    $this->addon = Addon::factory()->create(['owner_id' => $this->owner->id, 'published_at' => now()->subDay()]);
    $this->menu = fn (User $user) => Livewire::actingAs($user)
        ->test('addon.action', [
            'addonId' => $this->addon->id,
            'addonName' => $this->addon->name,
            'addonDisabled' => false,
            'addonPublished' => true,
            'addonDetached' => false,
        ])
        ->call('loadMenu');
    $this->statsUrl = route('addon.stats', ['addonId' => $this->addon->id, 'slug' => $this->addon->slug]);
});

it('shows the stats link to the owner', function (): void {
    ($this->menu)($this->owner)->assertSee($this->statsUrl);
});

it('shows the stats link to staff administrators', function (): void {
    ($this->menu)(User::factory()->admin()->create())->assertSee($this->statsUrl);
});

it('hides the stats link from moderators', function (): void {
    ($this->menu)(User::factory()->moderator()->create())->assertDontSee($this->statsUrl);
});

it('shows the link to a maintainer with ViewStats and hides it from one without', function (): void {
    $this->addon->addCollaborator($with = User::factory()->create(), [CollaboratorPermission::ViewStats]);
    $this->addon->addCollaborator($without = User::factory()->create(), [CollaboratorPermission::EditDetails]);

    ($this->menu)($with)->assertSee($this->statsUrl);
    ($this->menu)($without)->assertDontSee($this->statsUrl);
});
