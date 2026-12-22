<?php

declare(strict_types=1);

use App\Actions\Comments\BanFromCommenting;
use App\Enums\CollaboratorPermission;
use App\Models\Addon;
use App\Models\CommentBan;
use App\Models\Mod;
use App\Models\Scopes\PublishedScope;
use App\Models\User;
use App\Traits\Livewire\LinksModerationReport;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component
{
    use LinksModerationReport;

    /** 'mod' or 'addon'. */
    #[Locked]
    public string $subjectType;

    #[Locked]
    public int $subjectId;

    #[Locked]
    public ?int $targetUserId = null;

    public string $reason = '';

    public string $duration = 'permanent';

    public bool $showBanModal = false;

    public function mount(string $subjectType, int $subjectId): void
    {
        abort_unless(in_array($subjectType, ['mod', 'addon'], true), 404);

        $this->subjectType = $subjectType;
        $this->subjectId = $subjectId;
    }

    #[Computed]
    public function subject(): Mod|Addon
    {
        $query = $this->subjectType === 'addon' ? Addon::query() : Mod::query();

        return $query->withoutGlobalScope(PublishedScope::class)->findOrFail($this->subjectId);
    }

    /**
     * The team bans freely; staff acting outside it must say why.
     */
    #[Computed]
    public function requiresReason(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $this->subject->staffModeration($user, CollaboratorPermission::BanFromComments);
    }

    #[Computed]
    public function target(): ?User
    {
        return $this->targetUserId !== null ? User::query()->find($this->targetUserId) : null;
    }

    /**
     * Opened from the comment menu's "Ban from commenting".
     */
    #[On('ban-from-commenting')]
    public function prepare(int $userId): void
    {
        $target = User::query()->findOrFail($userId);

        $this->authorize('ban', [CommentBan::class, $this->subject, $target]);

        $this->targetUserId = $target->id;
        $this->reset('reason', 'duration');
        $this->resetModerationReport();
        unset($this->target);

        $this->showBanModal = true;
    }

    public function ban(): void
    {
        $target = $this->target;

        abort_unless($target instanceof User, 404);

        $this->authorize('ban', [CommentBan::class, $this->subject, $target]);

        $this->validate([
            'reason' => [$this->requiresReason ? 'required' : 'nullable', 'string', 'max:500'],
            'duration' => ['required', Rule::in(['7', '30', 'permanent'])],
        ]);

        /** @var User $actor */
        $actor = Auth::user();
        $reason = mb_trim($this->reason);

        $this->withModerationReport($reason, fn () => resolve(BanFromCommenting::class)->execute(
            $this->subject,
            $target,
            $actor,
            $reason === '' ? null : $reason,
            $this->duration === 'permanent' ? null : now()->addDays((int) $this->duration),
        ), 'reason');

        $this->showBanModal = false;
        $this->resetModerationReport();
        Flux::toast(
            text: __(':name can no longer comment on :subject.', ['name' => $target->name, 'subject' => $this->subject->name]),
            variant: 'success',
        );

        $this->dispatch('comment-ban-updated');
    }
};
