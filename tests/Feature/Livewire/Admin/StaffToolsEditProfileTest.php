<?php

declare(strict_types=1);

use App\Enums\TrackingEventType;
use App\Models\TrackingEvent;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->staff = User::factory()->admin()->create();
    $this->target = User::factory()->create(['name' => 'OldName', 'about' => 'Old bio']);
});

it('prefills the current name and about', function (): void {
    Livewire::actingAs($this->staff)
        ->test('admin.staff-tools.user-tool', ['userId' => $this->target->id])
        ->call('confirm', 'editProfile')
        ->assertSet('profileName', 'OldName')
        ->assertSet('profileAbout', 'Old bio');
});

it('edits the profile through the tool', function (): void {
    Livewire::actingAs($this->staff)
        ->test('admin.staff-tools.user-tool', ['userId' => $this->target->id])
        ->call('confirm', 'editProfile')
        ->set('profileName', 'NewName')
        ->set('profileAbout', 'Clean bio')
        ->set('reason', 'Offensive bio')
        ->set('userMessage', 'Please keep your profile clean.')
        ->call('runAction')
        ->assertHasNoErrors();

    expect($this->target->fresh())
        ->name->toBe('NewName')
        ->about->toBe('Clean bio');
});

it('shows a taken name under the name field', function (): void {
    User::factory()->create(['name' => 'Taken']);

    Livewire::actingAs($this->staff)
        ->test('admin.staff-tools.user-tool', ['userId' => $this->target->id])
        ->call('confirm', 'editProfile')
        ->set('profileName', 'Taken')
        ->set('reason', 'Reason')
        ->set('userMessage', 'Message')
        ->call('runAction')
        ->assertHasErrors(['name']);

    expect($this->target->fresh()->name)->toBe('OldName');
});

it('renames a user whose existing about is over the current limit', function (): void {
    $this->target->forceFill(['about' => str_repeat('a', 600)])->save();

    Livewire::actingAs($this->staff)
        ->test('admin.staff-tools.user-tool', ['userId' => $this->target->id])
        ->call('confirm', 'editProfile')
        ->set('profileName', 'NewName')
        ->set('reason', 'Offensive name')
        ->set('userMessage', 'Message')
        ->call('runAction')
        ->assertHasNoErrors();

    expect($this->target->fresh()->name)->toBe('NewName');
});

it('reports an unchanged profile in the modal', function (): void {
    Livewire::actingAs($this->staff)
        ->test('admin.staff-tools.user-tool', ['userId' => $this->target->id])
        ->call('confirm', 'editProfile')
        ->set('reason', 'Reason')
        ->set('userMessage', 'Message')
        ->call('runAction')
        ->assertHasErrors(['action']);

    expect(TrackingEvent::query()->where('event_name', TrackingEventType::USER_PROFILE_EDIT->value)->exists())->toBeFalse();
});
