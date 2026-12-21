<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Models\Addon;
use App\Models\User;
use App\Policies\AddonPolicy;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();
    $this->owner = User::factory()->create();
    $this->addon = Addon::factory()->create(['owner_id' => $this->owner->id]);
    $this->policy = new AddonPolicy;
});

it('lets the owner view stats', function (): void {
    expect($this->policy->viewStats($this->owner, $this->addon))->toBeTrue();
});

it('lets a member with ViewStats view stats', function (): void {
    expect(rolesAllowed(collaboratorRoles($this->addon, CollaboratorPermission::ViewStats), 'viewStats', $this->addon))->toBe([
        'owner' => true, 'holder' => true, 'member' => false, 'invitee' => false,
        'stranger' => false, 'moderator' => false, 'admin' => true,
    ]);
});

it("lets staff administrators view any addon's stats", function (): void {
    expect($this->policy->viewStats(User::factory()->admin()->create(), $this->addon))->toBeTrue();
});

it('denies moderators and senior moderators', function (): void {
    expect($this->policy->viewStats(User::factory()->moderator()->create(), $this->addon))->toBeFalse()
        ->and($this->policy->viewStats(User::factory()->seniorModerator()->create(), $this->addon))->toBeFalse();
});

it('denies other users', function (): void {
    expect($this->policy->viewStats(User::factory()->create(), $this->addon))->toBeFalse();
});

it('denies an owner whose email is not verified', function (): void {
    $unverified = User::factory()->unverified()->create();
    $addon = Addon::factory()->create(['owner_id' => $unverified->id]);

    expect($this->policy->viewStats($unverified, $addon))->toBeFalse();
});
