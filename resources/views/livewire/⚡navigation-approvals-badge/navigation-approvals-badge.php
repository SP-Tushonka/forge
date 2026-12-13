<?php

declare(strict_types=1);

use App\Enums\ModDiscordThreadStatus;
use App\Models\ModDiscordThread;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component
{
    public int $pendingCount = 0;

    public function mount(): void
    {
        $this->loadPendingCount();
    }

    #[On('navigate')]
    public function refreshOnNavigate(): void
    {
        $this->loadPendingCount();
    }

    private function loadPendingCount(): void
    {
        $user = Auth::user();

        $this->pendingCount = $user !== null && $user->can('viewAny', ModDiscordThread::class)
            ? ModDiscordThread::query()->where('status', ModDiscordThreadStatus::Pending)->count()
            : 0;
    }
};
