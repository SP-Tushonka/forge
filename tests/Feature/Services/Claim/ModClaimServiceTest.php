<?php

declare(strict_types=1);

use App\Enums\ClaimVerificationMethod;
use App\Enums\ModClaimStatus;
use App\Models\CollaboratorInvitation;
use App\Models\CommentBan;
use App\Models\Mod;
use App\Models\ModClaim;
use App\Models\User;
use App\Services\Claim\ModClaimService;

it('drops the claimant\'s membership and invite when a claim is awarded', function (): void {
    $claimant = User::factory()->create();
    $mod = Mod::factory()->create(['owner_id' => null]);
    $mod->addCollaborator($claimant);
    CollaboratorInvitation::factory()->for($mod, 'authorable')->for($claimant, 'user')->create();
    $claim = ModClaim::factory()->for($mod)->for($claimant)->create();

    $awarded = resolve(ModClaimService::class)->award($claim, ClaimVerificationMethod::Manual);

    expect($awarded)->toBeTrue()
        ->and($mod->fresh()->owner_id)->toBe($claimant->id)
        ->and($claim->fresh()->status)->toBe(ModClaimStatus::Verified)
        ->and($mod->memberships()->where('user_id', $claimant->id)->exists())->toBeFalse()
        ->and($mod->collaboratorInvitations()->where('user_id', $claimant->id)->exists())->toBeFalse();
});

it('lifts the claimant\'s comment ban when a claim is awarded', function (): void {
    $claimant = User::factory()->create();
    $mod = Mod::factory()->create(['owner_id' => null]);
    CommentBan::factory()->for($mod, 'bannable')->for($claimant, 'user')->create();
    $claim = ModClaim::factory()->for($mod)->for($claimant)->create();

    resolve(ModClaimService::class)->award($claim, ClaimVerificationMethod::Manual);

    expect($mod->commentBans()->where('user_id', $claimant->id)->exists())->toBeFalse();
});

it('awards nothing and keeps the team when the mod is already owned', function (): void {
    $claimant = User::factory()->create();
    $mod = Mod::factory()->create();
    $mod->addCollaborator($claimant);
    $claim = ModClaim::factory()->for($mod)->for($claimant)->create();

    $awarded = resolve(ModClaimService::class)->award($claim, ClaimVerificationMethod::Manual);

    expect($awarded)->toBeFalse()
        ->and($mod->fresh()->owner_id)->not->toBe($claimant->id)
        ->and($mod->memberships()->where('user_id', $claimant->id)->exists())->toBeTrue();
});
