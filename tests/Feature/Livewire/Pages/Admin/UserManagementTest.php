<?php

declare(strict_types=1);

use App\Enums\TrackingEventType;
use App\Models\Ban;
use App\Models\TrackingEvent;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
});

it('requires a reason to ban', function (): void {
    $user = User::factory()->create();

    Livewire::test('pages::admin.user-management')
        ->call('showBanUser', $user->id)
        ->set('banDuration', '24_hours')
        ->set('banReason', '   ')
        ->call('banUser')
        ->assertHasErrors(['banReason' => 'required']);

    expect($user->fresh()->isBanned())->toBeFalse();
});

it('requires a reason to unban and records it', function (): void {
    $user = User::factory()->create();
    $user->ban();

    Livewire::test('pages::admin.user-management')
        ->call('showUnbanUser', $user->id)
        ->call('unbanUser')
        ->assertHasErrors(['unbanReason' => 'required']);

    expect($user->fresh()->isBanned())->toBeTrue();

    Livewire::test('pages::admin.user-management')
        ->call('showUnbanUser', $user->id)
        ->set('unbanReason', 'Appeal accepted')
        ->call('unbanUser')
        ->assertHasNoErrors();

    $unban = TrackingEvent::query()->where('event_name', TrackingEventType::USER_UNBAN->value)->sole();

    expect($user->fresh()->isBanned())->toBeFalse()
        ->and($unban->reason)->toBe('Appeal accepted');
});

it('requires a reason to ban or unban an IP and records it', function (): void {
    $ip = '203.0.113.5';

    $component = Livewire::test('pages::admin.user-management')
        ->set('ipBanReason', '   ')
        ->call('toggleIpBan', $ip)
        ->assertHasErrors(['ipBanReason' => 'required']);

    expect(Ban::query()->where('ip', $ip)->exists())->toBeFalse();

    $component->set('ipBanReason', 'Ban evasion')
        ->call('toggleIpBan', $ip)
        ->assertHasNoErrors();

    $ban = TrackingEvent::query()->where('event_name', TrackingEventType::IP_BAN->value)->sole();

    expect(Ban::query()->where('ip', $ip)->exists())->toBeTrue()
        ->and($ban->is_moderation_action)->toBeTrue()
        ->and($ban->reason)->toBe('Ban evasion');

    $component->call('toggleIpBan', $ip)->assertHasNoErrors();

    $unban = TrackingEvent::query()->where('event_name', TrackingEventType::IP_UNBAN->value)->sole();

    expect($unban->is_moderation_action)->toBeTrue()
        ->and($unban->reason)->toBe('Ban evasion');
});

it('does not carry an IP ban reason over to the next user', function (): void {
    $first = User::factory()->create();
    $second = User::factory()->create();

    Livewire::test('pages::admin.user-management')
        ->call('showUserIpAddresses', $first->id)
        ->set('ipBanReason', 'Ban evasion by the first user')
        ->set('showIpModal', false)
        ->call('showUserIpAddresses', $second->id)
        ->assertSet('ipBanReason', '');
});

it('links an IP ban to the user whose panel it came from', function (): void {
    $user = User::factory()->create();

    Livewire::test('pages::admin.user-management')
        ->call('showUserIpAddresses', $user->id)
        ->set('ipBanReason', 'Ban evasion')
        ->call('toggleIpBan', '203.0.113.7');

    $ban = TrackingEvent::query()->where('event_name', TrackingEventType::IP_BAN->value)->sole();

    expect($ban->event_data['user_id'])->toBe($user->id);

    Livewire::test('pages::admin.moderation-history', ['type' => 'user', 'id' => $user->id])
        ->assertSee('Banned IP address');
});

it('offers changing a ban only for banned members and shows the new end', function (): void {
    $user = User::factory()->create();

    $page = Livewire::test('pages::admin.user-management')->assertDontSee('Change Ban');

    $ban = $user->ban(['expired_at' => now()->addDays(7)]);
    $page->dispatch('ban-changed')
        ->assertSee('Change Ban')
        ->assertSeeHtml(sprintf("\$dispatch('change-ban', { userId: %d })", $user->id))
        ->assertSee(now()->addDays(7)->format('M j, Y g:i A'));

    $ban->update(['expired_at' => now()->addDays(14)]);
    $page->dispatch('ban-changed')->assertSee(now()->addDays(14)->format('M j, Y g:i A'));
});
