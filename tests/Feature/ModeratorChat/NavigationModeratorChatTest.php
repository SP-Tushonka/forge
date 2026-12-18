<?php

declare(strict_types=1);

use App\Enums\TrackingEventType;
use App\Models\Conversation;
use App\Models\Mod;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Services\ModeratorChatService;
use Livewire\Livewire;

/**
 * A Moderator chat started by an action the given staff member took on a mod the user owns.
 */
function staffNavChat(User $user, User $actor): Conversation
{
    $mod = Mod::factory()->create(['owner_id' => $user->id]);
    $event = TrackingEvent::query()->create([
        'event_name' => TrackingEventType::MOD_DISABLE->value,
        'visitable_type' => $mod->getMorphClass(),
        'visitable_id' => $mod->getKey(),
        'visitor_type' => $actor->getMorphClass(),
        'visitor_id' => $actor->id,
        'is_moderation_action' => true,
        'reason' => 'Internal note',
    ]);

    return resolve(ModeratorChatService::class)->postActionEntry($event, $mod, 'Please fix the readme.')->sole()->conversation;
}

it('the shield button shows only to staff', function (): void {
    $this->actingAs(User::factory()->create());

    $this->blade('<x-navigation-menu />')
        ->assertDontSee('Moderator chats')
        ->assertDontSee(route('moderator-chat'), false);

    $this->actingAs(User::factory()->moderator()->create());

    $this->blade('<x-navigation-menu />')
        ->assertSee('Moderator chats')
        ->assertSee(route('moderator-chat'), false);
});

it('its badge counts open chats waiting on staff', function (): void {
    $viewer = User::factory()->moderator()->create();
    $actor = User::factory()->moderator()->create();

    $waitingUser = User::factory()->create(['name' => 'Waiting Wanda']);
    staffNavChat($waitingUser, $actor)->messages()->create(['user_id' => $waitingUser->id, 'content' => 'Why?']);

    staffNavChat(User::factory()->create(), $actor);

    $closedUser = User::factory()->create();
    $closed = staffNavChat($closedUser, $actor);
    $closed->messages()->create(['user_id' => $closedUser->id, 'content' => 'Hello?']);
    $closed->update(['last_message_at' => now()->subDays(7)]);

    staffNavChat($viewer, $actor)->messages()->create(['user_id' => $viewer->id, 'content' => 'About my mod.']);

    $component = Livewire::actingAs($viewer)
        ->test('navigation-moderator-chat')
        ->assertSee('Waiting Wanda')
        ->assertSee('View all')
        ->assertSeeHtml(route('moderator-chat'));

    expect($component->get('waitingCount'))->toBe(1);
});

it('a chat marked viewed stops waiting until the user writes again', function (): void {
    $viewer = User::factory()->moderator()->create();
    $user = User::factory()->create();
    $chat = staffNavChat($user, User::factory()->moderator()->create());
    $ok = $chat->messages()->create(['user_id' => $user->id, 'content' => 'ok']);
    $chat->update(['waiting_dismissed_message_id' => $ok->id]);

    $component = Livewire::actingAs($viewer)
        ->test('navigation-moderator-chat')
        ->assertDontSee('Waiting');

    expect($component->get('waitingCount'))->toBe(0)
        ->and($chat->fresh()->isWaitingOnStaff(User::moderatorAccountId()))->toBeFalse();

    $chat->messages()->create(['user_id' => $user->id, 'content' => 'One more thing.']);

    $component = Livewire::actingAs($viewer)
        ->test('navigation-moderator-chat')
        ->assertSee('Waiting');

    expect($component->get('waitingCount'))->toBe(1)
        ->and($chat->fresh()->isWaitingOnStaff(User::moderatorAccountId()))->toBeTrue();
});

it('rendering the nav as staff does not create the Moderator user', function (): void {
    $component = Livewire::actingAs(User::factory()->moderator()->create())->test('navigation-moderator-chat');

    expect($component->get('waitingCount'))->toBe(0)
        ->and(User::query()->withoutGlobalScopes()->whereNotNull('system_key')->count())->toBe(0);
});
