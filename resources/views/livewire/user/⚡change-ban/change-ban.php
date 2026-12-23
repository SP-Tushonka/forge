<?php

declare(strict_types=1);

use App\Actions\Staff\ChangeBan;
use App\Exceptions\StaffActionException;
use App\Models\Ban;
use App\Models\User;
use App\Traits\Livewire\LinksModerationReport;
use App\Traits\Livewire\PicksBanDuration;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component
{
    use LinksModerationReport;
    use PicksBanDuration;

    #[Locked]
    public ?int $targetUserId = null;

    public string $banReason = '';

    public string $changeReason = '';

    public bool $showModal = false;

    #[Computed]
    public function target(): ?User
    {
        return $this->targetUserId !== null ? User::query()->find($this->targetUserId) : null;
    }

    #[Computed]
    public function currentBan(): ?Ban
    {
        return $this->target?->banInForce();
    }

    /**
     * Opened from "Change Ban" on the profile and in User Management.
     */
    #[On('change-ban')]
    public function prepare(int $userId): void
    {
        $target = User::query()->findOrFail($userId);

        $this->authorize('ban', $target);

        $this->targetUserId = $target->id;
        unset($this->target, $this->currentBan);

        $ban = $this->currentBan;

        if (! $ban instanceof Ban) {
            $this->closeAfterFailure(__('This ban has already ended.'));

            return;
        }

        $this->resetValidation();
        $this->resetBanDuration();
        $this->resetModerationReport();
        $this->banDuration = ChangeBan::KEEP;
        $this->banReason = (string) $ban->comment;
        $this->changeReason = '';
        $this->showModal = true;
    }

    public function save(): void
    {
        $target = $this->target;

        abort_unless($target instanceof User, 404);

        $this->authorize('ban', $target);

        $this->validate([
            'banReason' => ['required', 'string', 'max:1000'],
            'changeReason' => ['required', 'string', 'max:800'],
            ...$this->banDurationRules(canKeep: true),
        ]);

        $ban = $this->currentBan;
        $sameEnd = $this->banDuration === ChangeBan::KEEP
            || ($this->banDuration === 'permanent' && $ban instanceof Ban && $ban->expired_at === null);

        if ($sameEnd && $this->banReason === $ban?->comment) {
            $this->addError('banDuration', __('Pick a new length or change the reason.'));

            return;
        }

        /** @var User $staff */
        $staff = auth()->user();

        try {
            $this->withModerationReport(
                $this->changeReason,
                fn () => resolve(ChangeBan::class)->execute($staff, $target, $this->chosenBanDuration(), $this->banReason, $this->changeReason),
                'changeReason',
            );
        } catch (StaffActionException $staffActionException) {
            $this->closeAfterFailure($staffActionException->getMessage());

            return;
        }

        $this->showModal = false;
        $this->resetModerationReport();
        Flux::toast(heading: __('Ban Changed'), text: __('The ban on :name has been changed.', ['name' => $target->name]), variant: 'success');
        $this->dispatch('ban-changed');
    }

    private function closeAfterFailure(string $message): void
    {
        $this->showModal = false;
        Flux::toast(text: $message, variant: 'danger');
        $this->dispatch('ban-changed');
    }
};
