<?php

declare(strict_types=1);

use App\Models\Conversation;
use App\Models\Report;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public function mount(): void
    {
        $this->authorize('viewAny', Report::class);
    }

    /**
     * Open chats whose last message is the user's. Shared by all staff, so any reply clears it for everyone.
     */
    #[Computed]
    public function waitingCount(): int
    {
        if ($this->moderatorId === null) {
            return 0;
        }

        return $this->openChats()
            ->whereHas('lastMessage', fn (Builder $query): Builder => $query->where('user_id', '!=', $this->moderatorId))
            ->count();
    }

    /**
     * @return Collection<int, Conversation>
     */
    #[Computed]
    public function recentChats(): Collection
    {
        return $this->openChats()
            ->with(['user1', 'user2', 'lastMessage.author'])
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->limit(5)
            ->get();
    }

    #[Computed]
    public function moderatorId(): ?int
    {
        return User::moderatorAccountId();
    }

    /**
     * Staff's own Moderator chats are left out: those they read as the user.
     *
     * @return Builder<Conversation>
     */
    private function openChats(): Builder
    {
        $viewerId = (int) Auth::id();

        return Conversation::query()
            ->openModeratorChats()
            ->where('user1_id', '!=', $viewerId)
            ->where('user2_id', '!=', $viewerId);
    }
};
