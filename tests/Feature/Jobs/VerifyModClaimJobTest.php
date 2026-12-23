<?php

declare(strict_types=1);

use App\Enums\ClaimAttemptOutcome;
use App\Enums\ModClaimStatus;
use App\Jobs\VerifyModClaimJob;
use App\Models\Mod;
use App\Models\ModClaim;
use App\Models\PublishingBlock;
use App\Models\SourceCodeLink;
use App\Services\Claim\ModClaimService;
use Illuminate\Support\Facades\Http;

it('leaves the claim pending when the token is found but the claimant is blocked', function (): void {
    $mod = Mod::factory()->create(['owner_id' => null]);
    $mod->sourceCodeLinks()->delete();
    SourceCodeLink::factory()->create(['sourceable_id' => $mod->id, 'url' => 'https://github.com/example/repo']);
    $claim = ModClaim::factory()->create(['mod_id' => $mod->id]);
    PublishingBlock::factory()->create(['user_id' => $claim->user_id]);
    Http::fake(['raw.githubusercontent.com/*' => Http::response($claim->token)]);

    $attempt = new VerifyModClaimJob($claim)->handle(resolve(ModClaimService::class));

    Http::assertSentCount(1);

    expect($attempt->outcome)->toBe(ClaimAttemptOutcome::ClaimantBlocked)
        ->and($claim->fresh()->status)->toBe(ModClaimStatus::Pending)
        ->and($mod->fresh()->owner_id)->toBeNull();
});
