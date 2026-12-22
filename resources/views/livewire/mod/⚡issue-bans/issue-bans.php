<?php

declare(strict_types=1);

use App\Actions\ModIssues\LiftModIssueBan;
use App\Models\Mod;
use App\Models\ModIssue;
use App\Models\ModIssueBan;
use App\Models\Scopes\PublishedScope;
use App\Models\User;
use App\Support\Timezone;
use App\Traits\Livewire\LinksModerationReport;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    use LinksModerationReport;

    #[Locked]
    public int $modId;

    public string $liftReason = '';

    public function mount(int $modId): void
    {
        $this->modId = $modId;

        $this->authorize('manageBans', [ModIssue::class, $this->mod]);
    }

    #[Computed]
    public function mod(): Mod
    {
        return Mod::query()->withoutGlobalScope(PublishedScope::class)->findOrFail($this->modId);
    }

    /**
     * Owners lift bans on their own tracker freely; staff must say why.
     */
    #[Computed]
    public function requiresReason(): bool
    {
        return Auth::user()?->isModOrAdmin() ?? false;
    }

    #[Computed]
    public function timezone(): string
    {
        return Timezone::resolve(Auth::user()?->timezone);
    }

    /**
     * Expired bans keep their row, so a later ban reuses it, but they are not shown.
     *
     * @return Collection<int, ModIssueBan>
     */
    #[Computed]
    public function bans(): Collection
    {
        return $this->mod->issueBans()->active()->with(['user', 'bannedBy'])->latest()->get();
    }

    public function unban(int $banId): void
    {
        $this->authorize('manageBans', [ModIssue::class, $this->mod]);

        if ($this->requiresReason) {
            $this->validate(['liftReason' => 'required|string|max:1000']);
        }

        /** @var User $actor */
        $actor = Auth::user();

        $reason = $this->requiresReason ? $this->liftReason : null;

        $this->withModerationReport($reason ?? '', fn () => resolve(LiftModIssueBan::class)->execute(
            $this->mod->issueBans()->findOrFail($banId),
            $actor,
            $reason,
        ), 'liftReason');

        $this->reset('liftReason');
        $this->resetModerationReport();
        unset($this->bans);

        Flux::toast(text: __('Ban lifted.'), variant: 'success');
    }
};
