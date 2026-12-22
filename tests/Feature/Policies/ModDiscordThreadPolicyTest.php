<?php

declare(strict_types=1);

use App\Enums\ModDiscordThreadStatus;
use App\Models\Mod;
use App\Models\ModDiscordThread;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

beforeEach(function (): void {
    $this->mod = Mod::factory()->create();
    $this->owner = $this->mod->owner;
});

it('lets only the verified, unbanned owner request a thread', function (): void {
    $maintainer = User::factory()->create();
    $this->mod->addCollaborator($maintainer);
    $admin = User::factory()->admin()->create();
    $unverified = User::factory()->unverified()->create();
    $bannedOwner = User::factory()->create();
    $bannedOwner->ban();

    $bannedMod = Mod::factory()->recycle($bannedOwner)->create();
    $unverifiedMod = Mod::factory()->recycle($unverified)->create();

    $can = fn (User $user, Mod $mod): bool => Gate::forUser($user)->allows('request', [ModDiscordThread::class, $mod]);

    expect($can($this->owner, $this->mod))->toBeTrue()
        ->and($can($maintainer, $this->mod))->toBeFalse()
        ->and($can($admin, $this->mod))->toBeFalse()
        ->and($can($unverified, $unverifiedMod))->toBeFalse()
        ->and($can($bannedOwner, $bannedMod))->toBeFalse();
});

it('lets only verified moderators and admins view and review requests', function (): void {
    $request = ModDiscordThread::factory()->for($this->mod)->create();

    $results = collect([
        User::factory()->moderator()->create(),
        User::factory()->admin()->create(),
        User::factory()->moderator()->unverified()->create(),
        $this->owner,
    ])->map(fn (User $user): array => [
        Gate::forUser($user)->allows('viewAny', ModDiscordThread::class),
        Gate::forUser($user)->allows('review', $request),
    ])->all();

    expect($results)->toBe([[true, true], [true, true], [false, false], [false, false]]);
});

it('lets the owner withdraw a pending or approved request only', function (ModDiscordThreadStatus $status, bool $allowed): void {
    $request = ModDiscordThread::factory()->for($this->mod)->create(['status' => $status]);

    expect(Gate::forUser($this->owner)->allows('withdraw', $request))->toBe($allowed);
})->with([
    'pending' => [ModDiscordThreadStatus::Pending, true],
    'approved' => [ModDiscordThreadStatus::Approved, true],
    'denied' => [ModDiscordThreadStatus::Denied, false],
]);

it('stops the previous owner withdrawing after a transfer', function (): void {
    $request = ModDiscordThread::factory()->for($this->mod)->create();
    $previous = $this->owner;
    $this->mod->update(['owner_id' => User::factory()->create()->id]);

    expect(Gate::forUser($previous)->allows('withdraw', $request->fresh()))->toBeFalse();
});
