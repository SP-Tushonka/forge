<?php

declare(strict_types=1);

use App\Actions\Staff\BanUser;
use App\Actions\Staff\UnbanUser;
use App\Models\User;
use App\Traits\Livewire\LinksModerationReport;
use Flux\Flux;
use Livewire\Attributes\Validate;
use Livewire\Component;

new class extends Component
{
    use LinksModerationReport;

    /** The user being viewed/acted upon */
    public User $user;

    /** The selected ban duration */
    #[Validate('required|string|in:1_hour,24_hours,7_days,30_days,permanent')]
    public string $duration = '';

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

        $this->validate();

        /** @var User $staff */
        $staff = auth()->user();

        $this->withModerationReport(
            $this->reason,
            fn () => resolve(BanUser::class)->execute($staff, $this->user, $this->duration, $this->reason ?: null),
            'reason',
        );

        Flux::toast(heading: 'User Banned', text: 'The user has been successfully banned.', variant: 'success');

        $this->showBanModal = false;
        $this->reset(['duration', 'reason']);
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

    /**
     * Get the available ban duration options for the modal.
     *
     * @return array<string, string> Array of duration keys and display labels
     */
    public function getDurationOptions(): array
    {
        return [
            '1_hour' => '1 Hour',
            '24_hours' => '24 Hours',
            '7_days' => '7 Days',
            '30_days' => '30 Days',
            'permanent' => 'Permanent',
        ];
    }
};
