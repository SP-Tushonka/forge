<?php

declare(strict_types=1);

use App\Actions\Staff\BanUser;
use App\Actions\Staff\UnbanUser;
use App\Models\User;
use App\Traits\Livewire\LinksModerationReport;
use App\Traits\Livewire\PicksBanDuration;
use Flux\Flux;
use Livewire\Attributes\On;
use Livewire\Attributes\Validate;
use Livewire\Component;

new #[On('ban-changed')] class extends Component
{
    use LinksModerationReport;
    use PicksBanDuration;

    /** The user being viewed/acted upon */
    public User $user;

    /** Reason for the ban or unban */
    #[Validate('required|string|max:255')]
    public string $reason = '';

    /** Controls visibility of the ban modal */
    public bool $showBanModal = false;

    /** Controls visibility of the unban modal */
    public bool $showUnbanModal = false;

    /**
     * Initialize the component with the target user.
     */
    public function mount(User $user): void
    {
        $this->user = $user;
    }

    /**
     * Ban the user with the specified duration and reason.
     *
     * Authorizes the action before proceeding.
     */
    public function ban(): void
    {
        $this->authorize('ban', $this->user);

        /** @var array<string, mixed> $rules */
        $rules = $this->getRules();
        $this->validate([...$rules, ...$this->banDurationRules()]);

        /** @var User $staff */
        $staff = auth()->user();

        $this->withModerationReport(
            $this->reason,
            fn () => resolve(BanUser::class)->execute($staff, $this->user, $this->chosenBanDuration(), $this->reason ?: null),
            'reason',
        );

        Flux::toast(heading: 'User Banned', text: 'The user has been successfully banned.', variant: 'success');

        $this->showBanModal = false;
        $this->reset('reason');
        $this->resetBanDuration();
        $this->resetModerationReport();
    }

    /**
     * Remove all bans from the user, restoring their access.
     *
     * Authorizes the action before proceeding.
     */
    public function unban(): void
    {
        $this->authorize('unban', $this->user);
        $this->validateOnly('reason');

        /** @var User $staff */
        $staff = auth()->user();

        $this->withModerationReport(
            $this->reason,
            fn () => resolve(UnbanUser::class)->execute($staff, $this->user, $this->reason),
            'reason',
        );

        Flux::toast(heading: 'User Unbanned', text: 'The user has been successfully unbanned.', variant: 'success');

        $this->showUnbanModal = false;
        $this->reset('reason');
        $this->resetModerationReport();
    }
};
