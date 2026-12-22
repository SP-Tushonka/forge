<?php

declare(strict_types=1);

use App\Models\User;
use App\Models\UserWarning;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->freezeSecond();
    $this->moderator = User::factory()->moderator()->create();
    $this->target = User::factory()->create();
});

it('says what the warning will do', function (): void {
    UserWarning::factory()->for($this->target)->create();

    Livewire::actingAs($this->moderator)->test('user.warn-action', ['user' => $this->target])
        ->assertSee('This will be their 2nd active warning. Confirming bans them for 7 days, until '.now()->addWeek()->format('F j, Y'));
});

it('says when no ban follows', function (): void {
    Livewire::actingAs($this->moderator)->test('user.warn-action', ['user' => $this->target])
        ->assertSee('This will be their 1st active warning. No ban.');
});

it('says when a longer ban already applies', function (): void {
    UserWarning::factory()->for($this->target)->create();
    $this->target->ban(['expired_at' => now()->addDays(20)]);

    Livewire::actingAs($this->moderator)->test('user.warn-action', ['user' => $this->target])
        ->assertSee('which is longer, so no new ban is added.');
});

it('recomputes the preview when the modal opens', function (): void {
    $component = Livewire::actingAs($this->moderator)->test('user.warn-action', ['user' => $this->target])
        ->assertSee('This will be their 1st active warning. No ban.');

    UserWarning::factory()->for($this->target)->create();

    $component->call('openWarnModal')
        ->assertSet('showWarnModal', true)
        ->assertSee('This will be their 2nd active warning.');
});

it('requires a reason and a user message', function (): void {
    Livewire::actingAs($this->moderator)->test('user.warn-action', ['user' => $this->target])
        ->set('reason', '')
        ->set('userMessage', '   ')
        ->call('warn')
        ->assertHasErrors(['reason' => 'required', 'userMessage' => 'required'])
        ->set('reason', str_repeat('a', 1001))
        ->set('userMessage', str_repeat('a', 1001))
        ->call('warn')
        ->assertHasErrors(['reason' => 'max', 'userMessage' => 'max']);

    expect(UserWarning::query()->count())->toBe(0);
});

it('warns the member and reloads the profile', function (): void {
    Livewire::actingAs($this->moderator)->test('user.warn-action', ['user' => $this->target])
        ->set('reason', 'Spam in comments')
        ->set('userMessage', 'Please stop posting links.')
        ->call('warn')
        ->assertHasNoErrors()
        ->assertRedirect(route('user.show', ['userId' => $this->target->id, 'slug' => $this->target->slug]));

    expect(UserWarning::query()->count())->toBe(1);
});

it('refuses members who may not warn', function (): void {
    $viewer = User::factory()->create();

    Livewire::actingAs($viewer)->test('user.warn-action', ['user' => $this->target])
        ->set('reason', 'x')
        ->set('userMessage', 'y')
        ->call('warn')
        ->assertForbidden();

    expect(UserWarning::query()->count())->toBe(0);
});
