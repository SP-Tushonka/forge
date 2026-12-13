<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Enums\ModDiscordThreadStatus;
use App\Models\DiscordThread;
use App\Models\DiscordViewer;
use App\Models\Mod;
use App\Models\ModDiscordThread;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function (): void {
    config(['discord-panel.enabled' => true, 'discord-panel.guild_id' => '1449152187339276000']);
    $this->freezeSecond();

    $this->owner = discordUser(1449152187339276001);
    DiscordViewer::factory()->create(['discord_user_id' => 1449152187339276001]);
    $this->mod = Mod::factory()->create(['owner_id' => $this->owner->id]);

    $this->panel = fn (?User $user = null) => Livewire::actingAs($user ?? $this->owner)
        ->test('mod.discord-thread-request', ['modId' => $this->mod->id]);
    $this->requestRow = function (array $thread = [], string $state = 'approved'): ModDiscordThread {
        $factory = ModDiscordThread::factory()->for($this->mod)->for(DiscordThread::factory()->create($thread), 'thread');

        return ($state === 'pending' ? $factory : $factory->{$state}())->create();
    };
});

it('is not found when the feature is off', function (): void {
    config(['discord-panel.enabled' => false]);

    ($this->panel)()->assertNotFound();
});

it('forbids a maintainer who is not the owner', function (): void {
    $maintainer = User::factory()->create();
    $this->mod->addCollaborator($maintainer, [CollaboratorPermission::ManageCollaborators]);

    ($this->panel)($maintainer)->assertForbidden();
});

it('offers the request button to a viewer owner', function (): void {
    ($this->panel)()
        ->assertSee('Request a Discord thread')
        ->assertDontSee('Waiting for moderator review');
});

it('explains linking to an owner without a Discord connection', function (): void {
    $owner = User::factory()->create();
    $this->mod->update(['owner_id' => $owner->id]);

    ($this->panel)($owner)
        ->assertSee('Link your Discord account')
        ->assertDontSee('Request a Discord thread');
});

it('explains joining to a linked owner who is not a viewer', function (): void {
    $owner = discordUser(1449152187339276002);
    $this->mod->update(['owner_id' => $owner->id]);

    ($this->panel)($owner)
        ->assertSee('cannot see the thread channel')
        ->assertDontSee('Request a Discord thread');
});

it('lists unlocked threads newest first and leaves out locked ones', function (): void {
    DiscordThread::factory()->create(['id' => 1449152187339276100, 'name' => 'Older thread']);
    DiscordThread::factory()->create(['id' => 1449152187339276300, 'name' => 'Newer thread']);
    DiscordThread::factory()->create(['id' => 1449152187339276200, 'name' => 'Archived thread', 'archived' => true]);
    DiscordThread::factory()->create(['id' => 1449152187339276400, 'name' => 'Locked thread', 'locked' => true]);

    $names = ($this->panel)()->instance()->threads->pluck('name')->all();

    expect($names)->toBe(['Newer thread', 'Archived thread', 'Older thread']);
});

it('caps the picker at twenty threads', function (): void {
    DiscordThread::factory()->count(25)->create();

    expect(($this->panel)()->instance()->threads)->toHaveCount(20);
});

it('filters the picker by name', function (): void {
    DiscordThread::factory()->create(['name' => 'Fika help']);
    DiscordThread::factory()->create(['name' => 'Realism questions']);

    $names = ($this->panel)()->set('search', 'fika')->instance()->threads->pluck('name')->all();

    expect($names)->toBe(['Fika help']);
});

it('treats LIKE wildcards in the search literally', function (): void {
    DiscordThread::factory()->create(['name' => 'Over 100% done']);
    DiscordThread::factory()->create(['name' => 'Over 1000 done']);
    DiscordThread::factory()->create(['name' => 'Over 100x done']);

    $names = ($this->panel)()->set('search', '100%')->instance()->threads->pluck('name')->all();

    expect($names)->toBe(['Over 100% done']);
});

it('marks a thread started by the second Discord connection of the owner', function (): void {
    $owner = discordUser(1449152187339276002, 1449152187339276003);
    DiscordViewer::factory()->create(['discord_user_id' => 1449152187339276003]);
    $this->mod->update(['owner_id' => $owner->id]);
    DiscordThread::factory()->create(['name' => 'Mine', 'owner_discord_id' => 1449152187339276003]);
    DiscordThread::factory()->create(['name' => 'Theirs', 'owner_discord_id' => 1449152187339276999]);

    $component = ($this->panel)($owner);

    expect($component->html())->toContain('Started by you')
        ->and($component->instance()->ownDiscordIds)->toContain(1449152187339276003);
});

it('sends option values as exact strings', function (): void {
    DiscordThread::factory()->create(['id' => 1449152187339276299]);

    ($this->panel)()->assertSee('1449152187339276299', false);
});

it('creates a pending request with the exact thread ID', function (): void {
    DiscordThread::factory()->create(['id' => 1449152187339276299, 'name' => 'Big ID']);

    ($this->panel)()
        ->set('threadId', '1449152187339276299')
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSee('Waiting for moderator review')
        ->assertSee('Big ID');

    $row = ModDiscordThread::query()->sole();

    expect((string) $row->discord_thread_id)->toBe('1449152187339276299')
        ->and($row->status)->toBe(ModDiscordThreadStatus::Pending)
        ->and($row->mod_id)->toBe($this->mod->id)
        ->and($row->requested_by_user_id)->toBe($this->owner->id);
});

it('rejects a locked thread submitted as a tampered option', function (): void {
    $locked = DiscordThread::factory()->create(['locked' => true]);

    ($this->panel)()
        ->set('threadId', (string) $locked->id)
        ->call('submit')
        ->assertHasErrors('threadId');

    expect(ModDiscordThread::query()->count())->toBe(0);
});

it('rate limits the sixth request within an hour', function (): void {
    $thread = DiscordThread::factory()->create();
    $component = ($this->panel)();

    foreach (range(1, 5) as $ignored) {
        $component->set('threadId', 'not a thread')->call('submit')->assertHasErrors('threadId');
    }

    $component->set('threadId', (string) $thread->id)
        ->call('submit')
        ->assertHasErrors('threadId')
        ->assertSee('Too many requests');

    expect(ModDiscordThread::query()->count())->toBe(0);
});

it('withdraws a pending request', function (): void {
    $row = ($this->requestRow)(state: 'pending');

    ($this->panel)()->call('withdraw', $row->id)->assertHasNoErrors();

    expect($row->refresh()->status)->toBe(ModDiscordThreadStatus::Withdrawn);
});

it('removes an approved thread by withdrawing it', function (): void {
    $row = ($this->requestRow)(['name' => 'Live thread']);

    ($this->panel)()
        ->assertSee('Live thread')
        ->assertSee('Open in Discord')
        ->assertSee('Request a different thread')
        ->call('withdraw', $row->id);

    expect($row->refresh()->status)->toBe(ModDiscordThreadStatus::Withdrawn);
});

it('shows the moderator reason after a denial and offers to request again', function (): void {
    $row = ($this->requestRow)(state: 'denied');

    ($this->panel)()
        ->assertSee($row->reason)
        ->assertSee('Request again');
});

it('says so when the approved thread was deleted in Discord', function (): void {
    ($this->requestRow)()->thread->delete();

    ($this->panel)()
        ->assertSee('deleted in Discord')
        ->assertSee('Request a different thread')
        ->assertDontSee('Open in Discord');
});
