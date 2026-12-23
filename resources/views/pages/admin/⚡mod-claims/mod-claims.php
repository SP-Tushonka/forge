<?php

declare(strict_types=1);

use App\Enums\ClaimAttemptOutcome;
use App\Enums\ClaimVerificationMethod;
use App\Enums\ModClaimStatus;
use App\Enums\TrackingEventType;
use App\Facades\Track;
use App\Models\ModClaim;
use App\Services\Claim\ModClaimService;
use App\Services\ModeratorChatService;
use App\Traits\Livewire\LinksModerationReport;
use Flux\Flux;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts::base')] #[Title('Mod Claims - The Forge')] class extends Component
{
    use LinksModerationReport;
    use WithPagination;

    /**
     * Show every claim rather than only those awaiting review.
     */
    public bool $showAll = false;

    public ?int $pendingClaimId = null;

    /** Either 'approve' or 'reject'. */
    public string $pendingDecision = '';

    public bool $showDecisionModal = false;

    public string $claimReason = '';

    public string $claimUserMessage = '';

    /**
     * Claims awaiting a decision. Only escalated claims appear by default: an unescalated pending claim is still with
     * the claimant, who may yet verify it automatically
     *
     * @return LengthAwarePaginator<int, ModClaim>
     */
    #[Computed]
    public function claims(): LengthAwarePaginator
    {
        return ModClaim::with(['user', 'mod.sourceCodeLinks'])
            ->unless($this->showAll, fn ($query) => $query
                ->where('status', ModClaimStatus::Pending)
                ->whereNotNull('escalated_at'))
            ->latest('escalated_at')->latest()
            ->paginate(25);
    }

    #[Computed]
    public function pendingClaim(): ?ModClaim
    {
        return $this->pendingClaimId === null ? null : ModClaim::with('mod')->find($this->pendingClaimId);
    }

    public function confirm(int $claimId, string $decision): void
    {
        abort_unless(in_array($decision, ['approve', 'reject'], true), 422);

        $this->authorize('moderate', ModClaim::query()->findOrFail($claimId));

        $this->pendingClaimId = $claimId;
        $this->pendingDecision = $decision;
        $this->claimReason = '';
        $this->claimUserMessage = '';
        $this->showDecisionModal = true;
        $this->resetModerationReport();
        $this->resetErrorBag();
    }

    public function cancel(): void
    {
        $this->showDecisionModal = false;
        $this->pendingClaimId = null;
        $this->pendingDecision = '';
        $this->claimReason = '';
        $this->claimUserMessage = '';
        $this->resetModerationReport();
    }

    /**
     * Grant or reject the pending claim. An approval only succeeds while the mod is still unowned and the claimant is
     * not blocked from mods.
     */
    public function decide(ModClaimService $claims, ModeratorChatService $chats): void
    {
        abort_unless($this->pendingClaimId !== null && in_array($this->pendingDecision, ['approve', 'reject'], true), 422);

        $claim = ModClaim::with('mod')->findOrFail($this->pendingClaimId);

        $this->authorize('moderate', $claim);

        $this->validate([
            'claimReason' => 'required|string|max:1000',
            'claimUserMessage' => 'required|string|max:1000',
        ]);

        $this->withModerationReport($this->claimReason, function () use ($claim, $claims, $chats): void {
            if ($this->pendingDecision === 'approve') {
                $this->approve($claim, $claims, $chats);
            } else {
                $this->reject($claim, $claims, $chats);
            }
        }, 'claimReason');

        $this->cancel();

        unset($this->claims);
    }

    private function approve(ModClaim $claim, ModClaimService $claims, ModeratorChatService $chats): void
    {
        $outcome = $claims->award($claim, ClaimVerificationMethod::Manual);

        if ($outcome === ClaimAttemptOutcome::ClaimantBlocked) {
            Flux::toast(heading: __('Claimant is blocked'), text: __("They are blocked from mods, so they can't be given this one. The claim stays open."), variant: 'danger');
        } elseif ($outcome === ClaimAttemptOutcome::Verified) {
            $event = Track::eventSync(TrackingEventType::MOD_CLAIM_VERIFIED, $claim->mod, isModerationAction: true, reason: $this->claimReason);

            $chats->postActionEntry($event, $claim, $this->claimUserMessage);

            Flux::toast(heading: __('Claim approved'), text: __('The mod has been assigned to the claimant.'), variant: 'success');
        } else {
            Flux::toast(heading: __('Already owned'), text: __('This mod gained an owner before the claim was approved.'), variant: 'danger');
        }
    }

    private function reject(ModClaim $claim, ModClaimService $claims, ModeratorChatService $chats): void
    {
        $claims->reject($claim);

        $event = Track::eventSync(TrackingEventType::MOD_CLAIM_REJECTED, $claim->mod, isModerationAction: true, reason: $this->claimReason);

        $chats->postActionEntry($event, $claim, $this->claimUserMessage);

        Flux::toast(heading: __('Claim rejected'), text: __('The claimant has not been given ownership.'), variant: 'default');
    }
};
