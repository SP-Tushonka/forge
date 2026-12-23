<?php

declare(strict_types=1);

use App\Actions\Staff\BlockFromPublishing;
use App\Actions\Staff\UnblockFromPublishing;
use App\Enums\PublishingBlockKind;
use App\Exceptions\StaffActionException;
use App\Models\PublishingBlock;
use App\Models\User;
use App\Traits\Livewire\LinksModerationReport;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    use LinksModerationReport;

    #[Locked]
    public User $user;

    #[Locked]
    public PublishingBlockKind $kind;

    public string $reason = '';

    public string $userMessage = '';

    public bool $republish = true;

    public bool $showModal = false;

    public function openModal(): void
    {
        $this->reset('reason', 'userMessage', 'republish');
        $this->resetValidation();
        $this->resetModerationReport();
        $this->showModal = true;
    }

    #[Computed]
    public function currentBlock(): ?PublishingBlock
    {
        return $this->user->publishingBlocks()->where('kind', $this->kind)->first();
    }

    /**
     * @return array{own: int, others: int}
     */
    #[Computed]
    public function affected(): array
    {
        return resolve(BlockFromPublishing::class)->affected($this->user, $this->kind);
    }

    #[Computed]
    public function restorableCount(): int
    {
        return resolve(UnblockFromPublishing::class)->restorableCount($this->user, $this->kind);
    }

    public function submitBlock(): void
    {
        $this->authorize('blockFromPublishing', $this->user);

        $this->submit(
            fn (User $staff) => resolve(BlockFromPublishing::class)->execute($staff, $this->user, $this->kind, $this->reason, $this->userMessage),
            __('Member Blocked'),
            __('The member is now blocked from :subjects.', ['subjects' => $this->kind->noun()]),
        );
    }

    public function submitUnblock(): void
    {
        $this->authorize('unblockFromPublishing', $this->user);

        $this->submit(
            fn (User $staff) => resolve(UnblockFromPublishing::class)->execute($staff, $this->user, $this->kind, $this->republish, $this->reason, $this->userMessage),
            __('Member Unblocked'),
            __('The member is no longer blocked from :subjects.', ['subjects' => $this->kind->noun()]),
        );
    }

    /**
     * @param  Closure(User): mixed  $action
     */
    private function submit(Closure $action, string $heading, string $text): void
    {
        $this->validate([
            'reason' => 'required|string|max:1000',
            'userMessage' => 'required|string|max:1000',
        ]);

        /** @var User $staff */
        $staff = auth()->user();

        try {
            $this->withModerationReport($this->reason, fn () => $action($staff), 'reason');
        } catch (StaffActionException $staffActionException) {
            Flux::toast(text: $staffActionException->getMessage(), variant: 'danger');
            $this->showModal = false;

            return;
        }

        Flux::toast(heading: $heading, text: $text, variant: 'success');
        $this->resetModerationReport();

        $this->redirect(route('user.show', ['userId' => $this->user->id, 'slug' => $this->user->slug]), navigate: true);
    }
};
