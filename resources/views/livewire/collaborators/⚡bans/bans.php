<?php

declare(strict_types=1);

use App\Actions\Comments\LiftCommentBan;
use App\Enums\CollaboratorPermission;
use App\Models\Addon;
use App\Models\CommentBan;
use App\Models\Mod;
use App\Models\ModIssue;
use App\Models\Scopes\PublishedScope;
use App\Models\User;
use App\Support\Timezone;
use App\Traits\Livewire\LinksModerationReport;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    use LinksModerationReport;

    /** 'mod' or 'addon'. */
    #[Locked]
    public string $subjectType;

    #[Locked]
    public int $subjectId;

    public string $liftReason = '';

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

    #[Computed]
    public function canManageCommentBans(): bool
    {
        return Gate::allows('manage', [CommentBan::class, $this->subject]);
    }

    /**
     * Only mods have issue trackers.
     */
    #[Computed]
    public function canManageIssueBans(): bool
    {
        return $this->subject instanceof Mod && Gate::allows('manageBans', [ModIssue::class, $this->subject]);
    }

    /**
     * The team lifts freely; staff acting outside it must say why.
     */
    #[Computed]
    public function requiresReason(): bool
    {
        return $this->subject->staffModeration($this->viewer(), CollaboratorPermission::BanFromComments);
    }

    /**
     * Expired bans keep their row, so a later ban reuses it, but they are not shown. A re-ban updates the row, so
     * updated_at is when the current ban was given.
     *
     * @return Collection<int, CommentBan>
     */
    #[Computed]
    public function commentBans(): Collection
    {
        return $this->subject->commentBans()->active()->with(['user', 'bannedBy'])->latest('updated_at')->get();
    }

    #[Computed]
    public function timezone(): string
    {
        return Timezone::resolve($this->viewer()->timezone);
    }

    public function liftCommentBan(int $banId): void
    {
        $this->authorize('manage', [CommentBan::class, $this->subject]);

        if ($this->requiresReason) {
            $this->validate(['liftReason' => 'required|string|max:1000']);
        }

        $reason = $this->requiresReason ? mb_trim($this->liftReason) : null;

        $this->withModerationReport($reason ?? '', fn () => resolve(LiftCommentBan::class)->execute(
            $this->subject->commentBans()->findOrFail($banId),
            $this->viewer(),
            $reason,
        ), 'liftReason');

        $this->reset('liftReason');
        $this->resetModerationReport();
        unset($this->commentBans);

        $this->dispatch('modal-close', name: 'lift-comment-ban-'.$banId);
        Flux::toast(text: __('Ban lifted.'), variant: 'success');
    }

    private function viewer(): User
    {
        $user = Auth::user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
};
