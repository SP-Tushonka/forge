<?php

declare(strict_types=1);

use App\Enums\TrackingEventType;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Models\UserRole;
use Livewire\Livewire;

it('shows ban button for admin viewing regular user', function (): void {
    $adminRole = UserRole::factory()->create(['name' => 'Staff']);
    $admin = User::factory()->create();
    $admin->assignRole($adminRole);

    $user = User::factory()->create();

    $component = Livewire::actingAs($admin)
        ->test('user.ban-action', ['user' => $user]);

    expect($admin->can('ban', $user))->toBeTrue()
        ->and($user->isBanned())->toBeFalse();

    $component->assertSee('Ban User');
});

it('shows unban button for admin viewing banned user', function (): void {
    $adminRole = UserRole::factory()->create(['name' => 'Staff']);
    $admin = User::factory()->create();
    $admin->assignRole($adminRole);

    $user = User::factory()->create();
    $user->ban();

    $component = Livewire::actingAs($admin)
        ->test('user.ban-action', ['user' => $user]);

    expect($admin->can('ban', $user))->toBeTrue()
        ->and($user->isBanned())->toBeTrue();

    $component->assertSee('Unban User');
});

it('does not show ban buttons for moderators', function (): void {
    $moderator = User::factory()->moderator()->create();
    $user = User::factory()->create();

    $component = Livewire::actingAs($moderator)
        ->test('user.ban-action', ['user' => $user]);

    expect($moderator->can('ban', $user))->toBeFalse();
});

it('does not show ban buttons for regular users', function (): void {
    $regularUser = User::factory()->create();
    $targetUser = User::factory()->create();

    $component = Livewire::actingAs($regularUser)
        ->test('user.ban-action', ['user' => $targetUser]);

    expect($regularUser->can('ban', $targetUser))->toBeFalse();
});

it('does not allow admin to ban other admin', function (): void {
    $adminRole = UserRole::factory()->create(['name' => 'Staff']);

    $admin1 = User::factory()->create();
    $admin1->assignRole($adminRole);

    $admin2 = User::factory()->create();
    $admin2->assignRole($adminRole);

    $component = Livewire::actingAs($admin1)
        ->test('user.ban-action', ['user' => $admin2]);

    expect($admin1->can('ban', $admin2))->toBeFalse();
});

it('does not allow admin to ban themselves', function (): void {
    $adminRole = UserRole::factory()->create(['name' => 'Staff']);
    $admin = User::factory()->create();
    $admin->assignRole($adminRole);

    $component = Livewire::actingAs($admin)
        ->test('user.ban-action', ['user' => $admin]);

    expect($admin->can('ban', $admin))->toBeFalse();
});

it('allows admin to ban user with duration', function (): void {
    $adminRole = UserRole::factory()->create(['name' => 'Staff']);
    $admin = User::factory()->create();
    $admin->assignRole($adminRole);

    $user = User::factory()->create();

    Livewire::actingAs($admin)
        ->test('user.ban-action', ['user' => $user])
        ->set('banDuration', '24_hours')
        ->set('reason', 'Testing ban functionality')
        ->call('ban');

    expect($user->fresh()->isBanned())->toBeTrue();

    $ban = $user->bans()->first();
    expect($ban)->not->toBeNull()
        ->and($ban->created_by_id)->toBe($admin->id)
        ->and($ban->comment)->toBe('Testing ban functionality')
        ->and($ban->expired_at)->not->toBeNull();
});

it('allows admin to ban user permanently', function (): void {
    $adminRole = UserRole::factory()->create(['name' => 'Staff']);
    $admin = User::factory()->create();
    $admin->assignRole($adminRole);

    $user = User::factory()->create();

    Livewire::actingAs($admin)
        ->test('user.ban-action', ['user' => $user])
        ->set('banDuration', 'permanent')
        ->set('reason', 'Rule violation')
        ->call('ban');

    expect($user->fresh()->isBanned())->toBeTrue();

    $ban = $user->bans()->first();
    expect($ban)->not->toBeNull()
        ->and($ban->expired_at)->toBeNull();
});

it('allows admin to unban user', function (): void {
    $adminRole = UserRole::factory()->create(['name' => 'Staff']);
    $admin = User::factory()->create();
    $admin->assignRole($adminRole);

    $user = User::factory()->create();
    $user->ban();

    expect($user->isBanned())->toBeTrue();

    Livewire::actingAs($admin)
        ->test('user.ban-action', ['user' => $user])
        ->set('reason', 'Rule violation')
        ->call('unban');

    expect($user->fresh()->isBanned())->toBeFalse();
});

it('records the ban and unban in the moderation log', function (): void {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();

    Livewire::actingAs($admin)
        ->test('user.ban-action', ['user' => $user])
        ->set('banDuration', '24_hours')
        ->set('reason', 'Harassing a mod author')
        ->call('ban');

    Livewire::actingAs($admin)
        ->test('user.ban-action', ['user' => $user->fresh()])
        ->set('reason', 'Rule violation')
        ->call('unban');

    $ban = TrackingEvent::query()->where('event_name', TrackingEventType::USER_BAN->value)->sole();
    $unban = TrackingEvent::query()->where('event_name', TrackingEventType::USER_UNBAN->value)->sole();

    expect($ban->is_moderation_action)->toBeTrue()
        ->and($ban->reason)->toBe('Harassing a mod author')
        ->and($ban->visitor_id)->toBe($admin->id)
        ->and($unban->is_moderation_action)->toBeTrue();
});

it('requires duration selection for ban', function (): void {
    $adminRole = UserRole::factory()->create(['name' => 'Staff']);
    $admin = User::factory()->create();
    $admin->assignRole($adminRole);

    $user = User::factory()->create();

    Livewire::actingAs($admin)
        ->test('user.ban-action', ['user' => $user])
        ->set('reason', 'Rule violation')
        ->call('ban')
        ->assertHasErrors(['banDuration']);
});

it('shows ban button for senior moderator viewing regular user', function (): void {
    $seniorMod = User::factory()->seniorModerator()->create();
    $user = User::factory()->create();

    $component = Livewire::actingAs($seniorMod)
        ->test('user.ban-action', ['user' => $user]);

    expect($seniorMod->can('ban', $user))->toBeTrue();
    $component->assertSee('Ban User');
});

it('shows ban button for senior moderator viewing moderator', function (): void {
    $seniorMod = User::factory()->seniorModerator()->create();
    $moderator = User::factory()->moderator()->create();

    expect($seniorMod->can('ban', $moderator))->toBeTrue();
});

it('does not allow senior moderator to ban staff', function (): void {
    $seniorMod = User::factory()->seniorModerator()->create();
    $staff = User::factory()->admin()->create();

    expect($seniorMod->can('ban', $staff))->toBeFalse();
});

it('does not allow senior moderator to ban another senior moderator', function (): void {
    $seniorMod1 = User::factory()->seniorModerator()->create();
    $seniorMod2 = User::factory()->seniorModerator()->create();

    expect($seniorMod1->can('ban', $seniorMod2))->toBeFalse();
});

it('does not allow senior moderator to ban themselves', function (): void {
    $seniorMod = User::factory()->seniorModerator()->create();

    expect($seniorMod->can('ban', $seniorMod))->toBeFalse();
});

it('allows senior moderator to ban and unban user', function (): void {
    $seniorMod = User::factory()->seniorModerator()->create();
    $user = User::factory()->create();

    Livewire::actingAs($seniorMod)
        ->test('user.ban-action', ['user' => $user])
        ->set('banDuration', '24_hours')
        ->set('reason', 'Rule violation')
        ->call('ban');

    expect($user->fresh()->isBanned())->toBeTrue();

    Livewire::actingAs($seniorMod)
        ->test('user.ban-action', ['user' => $user->fresh()])
        ->set('reason', 'Rule violation')
        ->call('unban');

    expect($user->fresh()->isBanned())->toBeFalse();
});

it('allows senior moderator to ban moderator', function (): void {
    $seniorMod = User::factory()->seniorModerator()->create();
    $moderator = User::factory()->moderator()->create();

    Livewire::actingAs($seniorMod)
        ->test('user.ban-action', ['user' => $moderator])
        ->set('banDuration', '7_days')
        ->set('reason', 'Rule violation')
        ->call('ban');

    expect($moderator->fresh()->isBanned())->toBeTrue();
});

it('requires a reason to ban', function (): void {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();

    Livewire::actingAs($admin)
        ->test('user.ban-action', ['user' => $user])
        ->set('banDuration', '24_hours')
        ->set('reason', '   ')
        ->call('ban')
        ->assertHasErrors(['reason' => 'required']);

    expect($user->fresh()->isBanned())->toBeFalse();
});

it('requires a reason to unban and records it', function (): void {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    $user->ban();

    Livewire::actingAs($admin)
        ->test('user.ban-action', ['user' => $user])
        ->set('reason', '')
        ->call('unban')
        ->assertHasErrors(['reason' => 'required']);

    expect($user->fresh()->isBanned())->toBeTrue();

    Livewire::actingAs($admin)
        ->test('user.ban-action', ['user' => $user->fresh()])
        ->set('reason', 'Appeal accepted')
        ->call('unban')
        ->assertHasNoErrors();

    $unban = TrackingEvent::query()->where('event_name', TrackingEventType::USER_UNBAN->value)->sole();

    expect($user->fresh()->isBanned())->toBeFalse()
        ->and($unban->reason)->toBe('Appeal accepted');
});

it('offers changing the ban only while the member is banned', function (): void {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();

    Livewire::actingAs($admin)->test('user.ban-action', ['user' => $user])->assertDontSee('Change Ban');

    $user->ban();

    $menu = Livewire::actingAs($admin)
        ->test('user.ban-action', ['user' => $user->fresh()])
        ->assertSeeInOrder(['Change Ban', 'Unban User'])
        ->assertSeeHtml(sprintf("\$dispatch('change-ban', { userId: %d })", $user->id));

    $user->unban();

    $menu->dispatch('ban-changed')->assertDontSee('Change Ban');
});
