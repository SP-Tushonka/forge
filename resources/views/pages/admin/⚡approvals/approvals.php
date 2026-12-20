<?php

declare(strict_types=1);

use App\Actions\DiscordThreads\ReviewModDiscordThread;
use App\Enums\ModDiscordThreadDecision;
use App\Enums\ModDiscordThreadStatus;
use App\Models\ModDiscordThread;
use App\Models\OAuthConnection;
use App\Models\User;
use App\Support\Discord\Snowflake;
use App\Traits\Livewire\LinksModerationReport;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts::base')] #[Title('Approvals - The Forge')] class extends Component
{
    use LinksModerationReport;
    use WithPagination;

    public ?int $selectedId = null;

    public string $reason = '';

    /** Either 'deny' or 'revoke'. */
    public string $decision = '';

    public bool $showDecisionModal = false;

    public function mount(): void
    {
        abort_unless(config()->boolean('discord-panel.enabled'), 404);

        $this->authorize('viewAny', ModDiscordThread::class);
    }

    /**
     * @return Collection<int, ModDiscordThread>
     */
    #[Computed]
    public function pending(): Collection
    {
        return ModDiscordThread::query()
            ->with(['mod.owner', 'thread'])
            ->where('status', ModDiscordThreadStatus::Pending)
            ->oldest()
            ->get();
    }

    /**
     * @return LengthAwarePaginator<int, ModDiscordThread>
     */
    #[Computed]
    public function history(): LengthAwarePaginator
    {
        return ModDiscordThread::query()
            ->with(['mod', 'thread', 'reviewedBy'])
            ->where('status', '!=', ModDiscordThreadStatus::Pending)
            ->orderByRaw('COALESCE(reviewed_at, updated_at) DESC')
            ->paginate(25, pageName: 'history');
    }

    /**
     * Other mods that already have the same thread approved, keyed by thread ID.
     *
     * @return Illuminate\Support\Collection<int, Illuminate\Support\Collection<int, ModDiscordThread>>
     */
    #[Computed]
    public function approvedElsewhere(): Illuminate\Support\Collection
    {
        $approved = ModDiscordThread::query()
            ->with('mod')
            ->where('status', ModDiscordThreadStatus::Approved)
            ->whereIn('discord_thread_id', $this->pending->pluck('discord_thread_id'))
            ->get();

        $byThread = [];

        foreach ($approved as $thread) {
            $byThread[$thread->discord_thread_id][] = $thread;
        }

        return collect($byThread)->map(fn (array $threads): Illuminate\Support\Collection => collect($threads));
    }

    /**
     * Whether each pending thread was started by one of its mod owner's Discord connections, keyed by request ID.
     *
     * @return array<int, bool>
     */
    #[Computed]
    public function startedByOwner(): array
    {
        $connections = OAuthConnection::query()
            ->where('provider', 'discord')
            ->whereIn('user_id', $this->pending->pluck('mod.owner_id')->filter()->unique())
            ->get(['user_id', 'provider_id'])
            ->groupBy('user_id')
            ->map(fn (Collection $rows): array => $rows->map(fn (OAuthConnection $row): ?int => Snowflake::parse((string) $row->provider_id))->all());

        return $this->pending
            ->mapWithKeys(fn (ModDiscordThread $request): array => [
                $request->id => $request->thread?->owner_discord_id !== null
                    && in_array($request->thread->owner_discord_id, $connections->get($request->mod->owner_id, []), true),
            ])
            ->all();
    }

    #[Computed]
    public function selectedRequest(): ?ModDiscordThread
    {
        return $this->selectedId === null ? null : ModDiscordThread::query()->with('mod')->find($this->selectedId);
    }

    public function approve(int $id, ReviewModDiscordThread $review): void
    {
        $request = ModDiscordThread::query()->findOrFail($id);

        $this->authorize('review', $request);
        $this->resetErrorBag();

        $review->execute($this->viewer(), $request, ModDiscordThreadDecision::Approve, null);

        Flux::toast(heading: __('Thread approved'), text: __('The thread is now available on the mod page.'), variant: 'success');

        $this->refreshLists();
    }

    public function confirm(int $id, string $decision): void
    {
        abort_unless(in_array($decision, ['deny', 'revoke'], true), 422);

        $this->authorize('review', ModDiscordThread::query()->findOrFail($id));

        $this->selectedId = $id;
        $this->decision = $decision;
        $this->reason = '';
        $this->showDecisionModal = true;
        $this->resetModerationReport();
        $this->resetErrorBag();
    }

    public function cancel(): void
    {
        $this->showDecisionModal = false;
        $this->selectedId = null;
        $this->decision = '';
        $this->reason = '';
        $this->resetModerationReport();
    }

    public function deny(ReviewModDiscordThread $review): void
    {
        $this->decide($review, ModDiscordThreadDecision::Deny);

        Flux::toast(heading: __('Request denied'), text: __('The owner has been notified.'), variant: 'default');
    }

    public function revoke(ReviewModDiscordThread $review): void
    {
        $this->decide($review, ModDiscordThreadDecision::Revoke);

        Flux::toast(heading: __('Approval revoked'), text: __('The thread no longer shows on the mod page.'), variant: 'default');
    }

    private function decide(ReviewModDiscordThread $review, ModDiscordThreadDecision $decision): void
    {
        abort_unless($this->selectedId !== null, 422);

        $request = ModDiscordThread::query()->findOrFail($this->selectedId);

        $this->authorize('review', $request);
        $this->resetErrorBag();

        $this->withModerationReport(
            $this->reason,
            fn () => $review->execute($this->viewer(), $request, $decision, $this->reason),
            'reason',
        );

        $this->cancel();
        $this->refreshLists();
    }

    private function refreshLists(): void
    {
        unset($this->pending, $this->history, $this->approvedElsewhere, $this->startedByOwner);
    }

    private function viewer(): User
    {
        $user = Auth::user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
};
