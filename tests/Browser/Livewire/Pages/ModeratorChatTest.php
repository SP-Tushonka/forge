<?php

declare(strict_types=1);

use App\Enums\TrackingEventType;
use App\Models\Conversation;
use App\Models\Mod;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Services\ModeratorChatService;

function browserModeratorChat(User $user, User $actor): Conversation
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

it('Mark as viewed clears the Waiting badge and the shield count', function (): void {
    $staff = User::factory()->moderator()->create();
    $user = User::factory()->create(['name' => 'Gotcha Greg']);
    $chat = browserModeratorChat($user, User::factory()->moderator()->create());
    $reply = $chat->messages()->create(['user_id' => $user->id, 'content' => 'gotcha']);
    $this->actingAs($staff);

    visit(route('moderator-chat', ['conversationHash' => $chat->hash_id]))
        ->on()->desktop()
        ->assertSee('Waiting')
        ->assertPresent('@moderator-chat-waiting-count')
        ->click('Mark as viewed')
        ->wait(1)
        ->assertDontSee('Mark as viewed')
        ->assertDontSee('Waiting')
        ->assertMissing('@moderator-chat-waiting-count')
        ->assertNoJavaScriptErrors();

    expect($chat->fresh()->waiting_dismissed_message_id)->toBe($reply->id);
});
