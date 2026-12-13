<?php

declare(strict_types=1);

use App\Enums\ModDiscordThreadStatus;
use App\Models\DiscordThread;
use App\Models\Mod;
use App\Models\ModDiscordThread;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function (): void {
    config(['discord-panel.enabled' => true, 'discord-panel.guild_id' => '1449152187339276000']);
    $this->freezeSecond();
    $this->pendingRequest = function (array $thread = [], ?User $owner = null): ModDiscordThread {
        $mod = Mod::factory()->create(['owner_id' => ($owner ?? User::factory()->create())->id]);

        return ModDiscordThread::factory()->for($mod)->for(DiscordThread::factory()->create($thread), 'thread')->create();
    };
});

it('forbids regular users and allows moderators', function (): void {
    $this->actingAs(User::factory()->create())->get(route('approvals'))->assertForbidden();
    $this->actingAs(User::factory()->moderator()->create())->get(route('approvals'))->assertOk();
});

it('is not found when the feature is off', function (): void {
    config(['discord-panel.enabled' => false]);

    $this->actingAs(User::factory()->moderator()->create())->get(route('approvals'))->assertNotFound();
});

it('shows a pending request with its owner, thread and link', function (): void {
    $owner = discordUser(1449152187339276299);
    $request = ($this->pendingRequest)(['name' => 'Fika help', 'owner_discord_id' => 1449152187339276299], $owner);
    discordUser(1449152187339276001);

    Livewire::actingAs(User::factory()->moderator()->create())
        ->test('pages::admin.approvals')
        ->assertSee($request->mod->name)
        ->assertSee($owner->name)
        ->assertSee('Fika help')
        ->assertSee('Open in Discord')
        ->assertSee('/channels/1449152187339276000/'.$request->discord_thread_id, false)
        ->assertSee('Started by the owner');
});

it('matches the starter against the owner second Discord connection', function (): void {
    $owner = discordUser(1449152187339276001, 1449152187339276299);
    ($this->pendingRequest)(['owner_discord_id' => 1449152187339276299], $owner);

    Livewire::actingAs(User::factory()->moderator()->create())
        ->test('pages::admin.approvals')
        ->assertSee('Started by the owner');
});

it('does not claim the owner started a thread someone else started', function (): void {
    ($this->pendingRequest)(['owner_discord_id' => 1449152187339276299], discordUser(1449152187339276001));

    Livewire::actingAs(User::factory()->moderator()->create())
        ->test('pages::admin.approvals')
        ->assertDontSee('Started by the owner');
});

it('labels archived, locked and deleted threads', function (): void {
    ($this->pendingRequest)(['archived' => true, 'locked' => true]);
    $gone = ($this->pendingRequest)();
    $gone->thread->delete();

    Livewire::actingAs(User::factory()->moderator()->create())
        ->test('pages::admin.approvals')
        ->assertSee('Archived')
        ->assertSee('Locked')
        ->assertSee('Deleted in Discord');
});

it('lists other mods where the thread is already approved', function (): void {
    $request = ($this->pendingRequest)();
    $other = Mod::factory()->create(['name' => 'Other Mod Name']);
    ModDiscordThread::factory()->for($other)->approved()->create(['discord_thread_id' => $request->discord_thread_id]);

    Livewire::actingAs(User::factory()->moderator()->create())
        ->test('pages::admin.approvals')
        ->assertSee('Also approved on')
        ->assertSee('Other Mod Name');
});

it('approves a request', function (): void {
    $request = ($this->pendingRequest)();
    $moderator = User::factory()->moderator()->create();

    Livewire::actingAs($moderator)
        ->test('pages::admin.approvals')
        ->call('approve', $request->id)
        ->assertHasNoErrors();

    expect($request->fresh())
        ->status->toBe(ModDiscordThreadStatus::Approved)
        ->reviewed_by_user_id->toBe($moderator->id);
});

it('surfaces the error when approving an already handled request', function (): void {
    $request = ($this->pendingRequest)();
    $request->update(['status' => ModDiscordThreadStatus::Denied]);

    Livewire::actingAs(User::factory()->moderator()->create())
        ->test('pages::admin.approvals')
        ->call('approve', $request->id)
        ->assertHasErrors('request');
});

it('requires a reason to deny', function (): void {
    $request = ($this->pendingRequest)();

    $page = Livewire::actingAs(User::factory()->moderator()->create())
        ->test('pages::admin.approvals')
        ->call('confirm', $request->id, 'deny')
        ->assertSet('showDecisionModal', true)
        ->call('deny')
        ->assertHasErrors('reason');

    expect($request->fresh()->status)->toBe(ModDiscordThreadStatus::Pending);

    $page->set('reason', 'Not a mod thread')
        ->call('deny')
        ->assertHasNoErrors()
        ->assertSet('showDecisionModal', false);

    expect($request->fresh())
        ->status->toBe(ModDiscordThreadStatus::Denied)
        ->reason->toBe('Not a mod thread');
});

it('revokes an approved request from history with a reason', function (): void {
    $request = ModDiscordThread::factory()->approved()->create();

    $page = Livewire::actingAs(User::factory()->moderator()->create())
        ->test('pages::admin.approvals')
        ->call('confirm', $request->id, 'revoke')
        ->call('revoke')
        ->assertHasErrors('reason');

    $page->set('reason', 'Off topic')->call('revoke')->assertHasNoErrors();

    expect($request->fresh()->status)->toBe(ModDiscordThreadStatus::Revoked);
});

it('lists decided rows with the reviewer name', function (): void {
    $reviewer = User::factory()->moderator()->create(['name' => 'Reviewer Rhea']);
    ModDiscordThread::factory()->denied()->create(['reviewed_by_user_id' => $reviewer->id]);

    Livewire::actingAs(User::factory()->moderator()->create())
        ->test('pages::admin.approvals')
        ->assertSee('Reviewer Rhea');
});

it('forbids regular users from mounting the page', function (): void {
    $request = ($this->pendingRequest)();

    Livewire::actingAs(User::factory()->create())
        ->test('pages::admin.approvals')
        ->assertForbidden();

    expect($request->fresh()->status)->toBe(ModDiscordThreadStatus::Pending);
});

it('shows the pending count in the navigation badge to moderators only', function (): void {
    ($this->pendingRequest)();
    ($this->pendingRequest)();

    Livewire::actingAs(User::factory()->moderator()->create())
        ->test('navigation-approvals-badge')
        ->assertSet('pendingCount', 2);

    Livewire::actingAs(User::factory()->create())
        ->test('navigation-approvals-badge')
        ->assertSet('pendingCount', 0)
        ->assertDontSee('bg-red-600', false);
});

it('forbids a regular user from approving', function (): void {
    $request = ($this->pendingRequest)();
    $page = Livewire::actingAs(User::factory()->moderator()->create())->test('pages::admin.approvals');

    $this->actingAs(User::factory()->create());

    $page->call('approve', $request->id)->assertForbidden();

    expect($request->fresh()->status)->toBe(ModDiscordThreadStatus::Pending);
});

it('forbids a regular user from starting a denial', function (): void {
    $request = ($this->pendingRequest)();
    $page = Livewire::actingAs(User::factory()->moderator()->create())->test('pages::admin.approvals');

    $this->actingAs(User::factory()->create());

    $page->call('confirm', $request->id, 'deny')->assertForbidden();

    expect($request->fresh()->status)->toBe(ModDiscordThreadStatus::Pending);
});

it('rejects a forged selected id that points at a non-pending row', function (): void {
    $request = ModDiscordThread::factory()->denied()->create();

    Livewire::actingAs(User::factory()->moderator()->create())
        ->test('pages::admin.approvals')
        ->set('selectedId', $request->id)
        ->set('reason', 'Forged')
        ->call('deny')
        ->assertHasErrors('request');

    expect($request->fresh()->status)->toBe(ModDiscordThreadStatus::Denied);
});
