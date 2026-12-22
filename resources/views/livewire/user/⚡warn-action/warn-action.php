<?php

declare(strict_types=1);

use App\Actions\Staff\IssueWarning;
use App\Models\User;
use App\Support\DataTransferObjects\WarningOutcome;
use App\Traits\Livewire\LinksModerationReport;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    use LinksModerationReport;

    public User $user;

    public string $reason = '';

    public string $userMessage = '';

    public bool $showWarnModal = false;

    public function mount(User $user): void
    {
        $this->user = $user;
    }

    public function openWarnModal(): void
    {
        $this->resetModerationReport();
        $this->showWarnModal = true;
    }

    #[Computed]
    public function outcome(): WarningOutcome
    {
        return resolve(IssueWarning::class)->outcomeFor($this->user);
    }

    public function warn(): void
    {
        $this->authorize('warn', $this->user);

        $this->validate([
            'reason' => 'required|string|max:1000',
            'userMessage' => 'required|string|max:1000',
        ]);

        /** @var User $staff */
        $staff = auth()->user();

        $this->withModerationReport(
            $this->reason,
            fn () => resolve(IssueWarning::class)->execute($staff, $this->user, $this->reason, $this->userMessage),
            'reason',
        );

        Flux::toast(heading: 'User Warned', text: 'The warning has been issued.', variant: 'success');
        $this->resetModerationReport();

        $this->redirect(route('user.show', ['userId' => $this->user->id, 'slug' => $this->user->slug]), navigate: true);
    }
};
