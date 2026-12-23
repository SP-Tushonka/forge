<?php

declare(strict_types=1);

use App\Enums\ModClaimStatus;
use App\Enums\TrackingEventType;
use App\Models\Message;
use App\Models\Mod;
use App\Models\ModClaim;
use App\Models\PublishingBlock;
use App\Models\TrackingEvent;
use App\Models\User;
use Livewire\Livewire;

dataset('claim decisions', [
    'approve' => ['approve', 'Mod claim approved', TrackingEventType::MOD_CLAIM_VERIFIED, ModClaimStatus::Verified],
    'reject' => ['reject', 'Mod claim rejected', TrackingEventType::MOD_CLAIM_REJECTED, ModClaimStatus::Rejected],
]);

it('claims need a reason and a user message, and post to the claimant', function (string $decision, string $title, TrackingEventType $event, ModClaimStatus $status): void {
    $staff = User::factory()->admin()->create();
    $mod = Mod::factory()->create(['name' => 'Foo', 'owner_id' => null]);
    $claim = ModClaim::factory()->escalated()->create(['mod_id' => $mod->id]);

    $page = Livewire::actingAs($staff)
        ->test('pages::admin.mod-claims')
        ->call('confirm', $claim->id, $decision)
        ->assertSet('showDecisionModal', true);

    $page->call('decide')
        ->assertHasErrors(['claimReason' => 'required', 'claimUserMessage' => 'required']);

    $page->set('claimReason', 'Token verified')
        ->set('claimUserMessage', '   ')
        ->call('decide')
        ->assertHasErrors(['claimUserMessage' => 'required']);

    $page->set('claimReason', str_repeat('a', 1001))
        ->set('claimUserMessage', 'Welcome.')
        ->call('decide')
        ->assertHasErrors(['claimReason' => 'max']);

    expect($claim->fresh()->status)->toBe(ModClaimStatus::Pending)
        ->and(Message::query()->count())->toBe(0);

    $page->set('claimReason', 'Token verified')
        ->set('claimUserMessage', 'Welcome.')
        ->call('decide')
        ->assertHasNoErrors()
        ->assertSet('showDecisionModal', false);

    $message = Message::query()->sole();

    expect($claim->fresh()->status)->toBe($status)
        ->and($message->conversation->moderatorChatUser()->id)->toBe($claim->user_id)
        ->and($message->content)->toBe("**{$title}:** Foo\n\nWelcome.");

    $tracked = TrackingEvent::query()->where('event_name', $event->value)->sole();

    expect($tracked->reason)->toBe('Token verified')
        ->and($tracked->visitable_id)->toBe($mod->id);
})->with('claim decisions');

it('an approval that loses the race posts nothing', function (): void {
    $staff = User::factory()->admin()->create();
    $mod = Mod::factory()->create(['name' => 'Foo', 'owner_id' => null]);
    $claim = ModClaim::factory()->escalated()->create(['mod_id' => $mod->id]);

    $page = Livewire::actingAs($staff)
        ->test('pages::admin.mod-claims')
        ->call('confirm', $claim->id, 'approve');

    $mod->update(['owner_id' => User::factory()->create()->id]);

    $page->set('claimReason', 'Token verified')
        ->set('claimUserMessage', 'Welcome.')
        ->call('decide')
        ->assertHasNoErrors();

    expect(Message::query()->count())->toBe(0);
});

it("tells the moderator why a blocked claimant can't be approved", function (): void {
    $staff = User::factory()->admin()->create();
    $mod = Mod::factory()->create(['owner_id' => null]);
    $claim = ModClaim::factory()->escalated()->create(['mod_id' => $mod->id]);
    PublishingBlock::factory()->create(['user_id' => $claim->user_id]);

    Livewire::actingAs($staff)
        ->test('pages::admin.mod-claims')
        ->call('confirm', $claim->id, 'approve')
        ->set('claimReason', 'Token verified')
        ->set('claimUserMessage', 'Welcome.')
        ->call('decide')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['heading'] ?? null) === 'Claimant is blocked');

    expect($claim->fresh()->status)->toBe(ModClaimStatus::Pending)
        ->and($mod->fresh()->owner_id)->toBeNull()
        ->and(Message::query()->count())->toBe(0)
        ->and(TrackingEvent::query()->where('event_name', TrackingEventType::MOD_CLAIM_VERIFIED->value)->exists())->toBeFalse();
});

it('refuses an unknown decision', function (): void {
    $staff = User::factory()->admin()->create();
    $claim = ModClaim::factory()->escalated()->create();

    Livewire::actingAs($staff)
        ->test('pages::admin.mod-claims')
        ->call('confirm', $claim->id, 'delete')
        ->assertStatus(422);
});
