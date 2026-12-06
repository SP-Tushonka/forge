<?php

declare(strict_types=1);

use App\Actions\Collaborators\LeaveCollaboration;
use App\Enums\TrackingEventType;
use App\Models\Collaborator;
use App\Models\Mod;
use App\Models\TrackingEvent;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    Notification::fake();
});

it('hides the unpublished mod at once', function (): void {
    $mod = Mod::factory()->unpublished()->create();
    $member = User::factory()->create();
    $membership = Collaborator::factory()->for($mod, 'authorable')->for($member, 'user')->create();

    $this->actingAs($member);

    // Warms the member's cached id set while they are still on the team.
    expect(Mod::query()->whereKey($mod->id)->exists())->toBeTrue();

    resolve(LeaveCollaboration::class)->execute($membership, $member);

    expect(Mod::query()->whereKey($mod->id)->exists())->toBeFalse()
        ->and($mod->isCollaborator($member))->toBeFalse()
        ->and(TrackingEvent::query()->where('event_name', TrackingEventType::COLLABORATOR_LEAVE->value)->sole()->event_data['user_id'])
        ->toBe($member->id);
});

it('never lets the owner leave', function (): void {
    $mod = Mod::factory()->create();
    $owner = $mod->owner;
    $membership = Collaborator::factory()->for($mod, 'authorable')->create();

    expect($mod->membershipFor($owner))->toBeNull()
        ->and(Gate::forUser($owner)->allows('leave', [Collaborator::class, $membership]))->toBeFalse()
        ->and(fn () => resolve(LeaveCollaboration::class)->execute($membership, $owner))->toThrow(AuthorizationException::class);
});
