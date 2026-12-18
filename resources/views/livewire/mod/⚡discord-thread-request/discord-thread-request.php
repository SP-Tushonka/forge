<?php

declare(strict_types=1);

use App\Actions\DiscordThreads\RequestModDiscordThread;
use App\Actions\DiscordThreads\WithdrawModDiscordThread;
use App\Enums\ModDiscordThreadStatus;
use App\Models\DiscordThread;
use App\Models\Mod;
use App\Models\ModDiscordThread;
use App\Models\User;
use App\Services\DiscordPanelService;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    #[Locked]
    public int $modId;

    public string $search = '';

    public ?string $threadId = null;

    public bool $showModal = false;

    public function mount(int $modId): void
    {
        abort_unless(config()->boolean('discord-panel.enabled'), 404);

        $this->modId = $modId;
        $this->authorizeRequest();
    }

    /**
     * 'viewer' can pick, 'not-linked' has no Discord connection, 'not-viewer' is linked but can't see the channel.
     */
    #[Computed]
    public function access(): string
    {
        $panel = resolve(DiscordPanelService::class);

        if ($panel->discordIds($this->viewer())->isEmpty()) {
            return 'not-linked';
        }

        return $panel->isViewer($this->viewer()) ? 'viewer' : 'not-viewer';
    }

    /**
     * @return Collection<int, ModDiscordThread>
     */
    #[Computed]
    public function requests(): Collection
    {
        return ModDiscordThread::query()
            ->with('thread')
            ->where('mod_id', $this->modId)
            ->latest('id')
            ->get();
    }

    #[Computed]
    public function pending(): ?ModDiscordThread
    {
        return $this->requests->firstWhere('status', ModDiscordThreadStatus::Pending);
    }

    #[Computed]
    public function approved(): ?ModDiscordThread
    {
        return $this->requests->firstWhere('status', ModDiscordThreadStatus::Approved);
    }

    /**
     * The newest request when the owner has nothing active and it ended in a denial or a revoke.
     */
    #[Computed]
    public function ended(): ?ModDiscordThread
    {
        if ($this->pending || $this->approved) {
            return null;
        }

        $latest = $this->requests->first();

        return $latest && in_array($latest->status, [ModDiscordThreadStatus::Denied, ModDiscordThreadStatus::Revoked], true)
            ? $latest
            : null;
    }

    /**
     * @return Collection<int, DiscordThread>
     */
    #[Computed]
    public function threads(): Collection
    {
        $query = DiscordThread::query()->where('locked', false);

        if ($this->search !== '') {
            $query->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($this->search)).'%']);
        }

        return $query->latest('id')->limit(config()->integer('discord-panel.picker_limit'))->get();
    }

    /**
     * @return list<int>
     */
    #[Computed]
    public function ownDiscordIds(): array
    {
        return array_values(resolve(DiscordPanelService::class)->discordIds($this->viewer())->all());
    }

    public function openModal(): void
    {
        $this->authorizeRequest();

        $this->reset('search', 'threadId');
        $this->resetErrorBag();
        $this->showModal = true;
    }

    public function submit(RequestModDiscordThread $request, DiscordPanelService $panel): void
    {
        $mod = $this->authorizeRequest();
        $user = $this->viewer();
        $this->resetErrorBag();

        if (! $panel->isViewer($user)) {
            $this->addError('threadId', __('Your Discord account cannot see the thread channel.'));

            return;
        }

        $key = 'discord-thread-request:'.$user->id;

        if (RateLimiter::tooManyAttempts($key, config()->integer('discord-panel.requests_per_hour'))) {
            $this->addError('threadId', __('Too many requests. Try again in :minutes minutes.', [
                'minutes' => max(1, (int) ceil(RateLimiter::availableIn($key) / 60)),
            ]));

            return;
        }

        RateLimiter::hit($key, 3600);

        $request->execute($user, $mod, (string) $this->threadId);

        $this->showModal = false;
        $this->reset('search', 'threadId');
        $this->forgetCached();

        Flux::toast(heading: __('Request sent'), text: __('A moderator will review it.'), variant: 'success');
    }

    public function withdraw(int $requestId, WithdrawModDiscordThread $action): void
    {
        $row = ModDiscordThread::query()->where('mod_id', $this->modId)->findOrFail($requestId);

        $this->authorize('withdraw', $row);
        $this->resetErrorBag();

        $action->execute($row);
        $this->forgetCached();

        Flux::toast(
            text: $row->status === ModDiscordThreadStatus::Approved ? __('Thread removed') : __('Request withdrawn'),
            variant: 'default',
        );
    }

    private function authorizeRequest(): Mod
    {
        $mod = Mod::query()->withoutGlobalScopes()->findOrFail($this->modId);

        $this->authorize('request', [ModDiscordThread::class, $mod]);

        return $mod;
    }

    private function forgetCached(): void
    {
        unset($this->requests, $this->pending, $this->approved, $this->ended, $this->threads);
    }

    private function viewer(): User
    {
        $user = Auth::user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
};
