<?php

declare(strict_types=1);

use App\Models\Addon;
use App\Models\AddonEndorsement;
use App\Models\User;
use Illuminate\Database\QueryException;

it('scopes to endorsements that currently stand', function (): void {
    $addon = Addon::factory()->create();

    AddonEndorsement::factory()->count(3)->for($addon)->create();
    AddonEndorsement::factory()->count(2)->for($addon)->revoked()->create();

    expect(AddonEndorsement::query()->count())->toBe(5)
        ->and(AddonEndorsement::query()->active()->count())->toBe(3)
        ->and($addon->endorsements()->count())->toBe(5);
});

it('allows only one endorsement row per user and addon', function (): void {
    $user = User::factory()->create();
    $addon = Addon::factory()->create();

    AddonEndorsement::factory()->for($user)->for($addon)->create();

    expect(fn (): AddonEndorsement => AddonEndorsement::factory()->for($user)->for($addon)->create())
        ->toThrow(QueryException::class);
});

it('deletes the endorsement when the user is deleted', function (): void {
    $user = User::factory()->create();
    $endorsement = AddonEndorsement::factory()->for($user)->create();

    $user->delete();

    expect(AddonEndorsement::query()->whereKey($endorsement->id)->exists())->toBeFalse();
});

it('deletes the endorsement when the addon is deleted', function (): void {
    $addon = Addon::factory()->create();
    $endorsement = AddonEndorsement::factory()->for($addon)->create();

    $addon->delete();

    expect(AddonEndorsement::query()->whereKey($endorsement->id)->exists())->toBeFalse();
});
