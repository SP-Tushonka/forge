<?php

declare(strict_types=1);

use App\Enums\DiscordPanelAccess;
use App\Models\DiscordMessage;
use App\Models\DiscordThread;
use App\Services\DiscordPanelService;
use App\Support\Discord\DiscordThreadReader;
use App\Support\Discord\Snowflake;
use App\Traits\Livewire\AuthorizesModTab;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Lazy;
use Livewire\Attributes\Renderless;
use Livewire\Component;

new #[Lazy] class extends Component
{
    use AuthorizesModTab;

    public int $listKey = 0;

    public function mount(int $modId): void
    {
        $this->modId = $modId;
        $this->authorizeModTab();
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $panel = resolve(DiscordPanelService::class);
        $access = $panel->access(Auth::user(), $this->mod);
        $thread = $access === DiscordPanelAccess::Viewer ? $panel->servableThread($this->mod) : null;

        if (! $thread instanceof DiscordThread) {
            return ['access' => $access];
        }

        $reader = resolve(DiscordThreadReader::class);
        $messages = $reader->latest($thread);
        $short = $messages->count() < config()->integer('discord-panel.page_size');
        $loading = $thread->backfilled_at === null;

        return [
            'access' => $access,
            'thread' => $thread,
            'atStart' => $short && ! $loading,
            'historyLoading' => $short && $loading,
            'empty' => $messages->isEmpty(),
            'messagesHtml' => $reader->render($messages, $this->mod, $thread, null, $short && ! $loading),
        ];
    }

    public function resetList(): void
    {
        // A reset renders a full page of messages, so it shares the older-page limit.
        if ($this->overLimit('older', config()->integer('discord-panel.older_per_minute'))) {
            $this->skipRender();

            return;
        }

        $this->listKey++;
    }

    /**
     * @return array<string, mixed>
     */
    #[Renderless]
    public function older(string $beforeId): array
    {
        $thread = $this->viewerThread();

        if (! $thread instanceof DiscordThread) {
            return ['denied' => true];
        }

        if ($this->overLimit('older', config()->integer('discord-panel.older_per_minute'))) {
            return ['limited' => true];
        }

        $before = Snowflake::parse($beforeId);

        if ($before === null) {
            return ['html' => '', 'atStart' => true, 'loading' => false, 'changed' => []];
        }

        $reader = resolve(DiscordThreadReader::class);
        $ownerIds = $reader->ownerIds($this->mod);
        $page = $reader->before($thread, $before);
        $short = $page->count() < config()->integer('discord-panel.page_size');
        // $thread was read before the page, so a finished backfill here means the page is complete.
        $loading = $short && $thread->backfilled_at === null;
        $atStart = $short && ! $loading;
        $first = $page->isEmpty() ? null : $reader->find($thread, $before);

        return [
            // The starter message has the thread's ID, so a panel that starts at that ID already shows it.
            'html' => $reader->render($page, $this->mod, $thread, null, $atStart && $before !== $thread->id, $ownerIds),
            'atStart' => $atStart,
            'loading' => $loading,
            // Rendered again below the new page, so its day divider and author header are not shown twice.
            'changed' => $first === null ? [] : [$beforeId => $reader->render(collect([$first]), $this->mod, $thread, $page->last(), false, $ownerIds)],
        ];
    }

    /**
     * @param  array<array-key, mixed>  $versions  message ID => the version the panel shows
     * @return array<string, mixed>
     */
    #[Renderless]
    public function reconcile(string $newestId, array $versions): array
    {
        $thread = $this->viewerThread();

        if (! $thread instanceof DiscordThread) {
            return ['denied' => true];
        }

        if ($this->overLimit('reconcile', config()->integer('discord-panel.reconcile_per_minute'))) {
            return ['limited' => true];
        }

        $newest = Snowflake::parse($newestId);
        $checked = $this->parseVersions($versions);

        if ($newest === null || $checked === null) {
            return ['reset' => true];
        }

        $reader = resolve(DiscordThreadReader::class);
        $result = $reader->reconcile($thread, $newest, $checked);

        if ($result->reset) {
            return ['reset' => true];
        }

        $ownerIds = $reader->ownerIds($this->mod);
        $render = fn (Collection $messages, DiscordMessage $first): string => $reader->render(
            $messages,
            $this->mod,
            $thread,
            $this->predecessor($thread, $first->id),
            false,
            $ownerIds,
        );
        $firstNewer = $result->newer->first();

        return [
            'newer' => $firstNewer === null ? '' : $render($result->newer, $firstNewer),
            'changed' => $result->changed
                ->mapWithKeys(fn (DiscordMessage $message): array => [(string) $message->id => $render((new Collection([$message]))->values(), $message)])
                ->all(),
            'deleted' => $result->deletedIds,
        ];
    }

    private function overLimit(string $action, int $perMinute): bool
    {
        $key = 'discord-panel-'.$action.':'.Auth::id();

        if (RateLimiter::tooManyAttempts($key, $perMinute)) {
            return true;
        }

        RateLimiter::hit($key, 60);

        return false;
    }

    private function viewerThread(): ?DiscordThread
    {
        $panel = resolve(DiscordPanelService::class);

        return $panel->access(Auth::user(), $this->mod) === DiscordPanelAccess::Viewer
            ? $panel->servableThread($this->mod)
            : null;
    }

    /**
     * Version 0 asks for a message to be rendered again whatever its stored version. The panel sends it for the
     * neighbours of a changed message: the next one, whose header depends on it, and the replies that quote it.
     *
     * @param  array<array-key, mixed>  $versions
     * @return array<int, int>|null null when any entry is malformed or there are too many
     */
    private function parseVersions(array $versions): ?array
    {
        if (count($versions) > config()->integer('discord-panel.reconcile_max_ids')) {
            return null;
        }

        $parsed = [];

        foreach ($versions as $id => $version) {
            $messageId = Snowflake::parse((string) $id);

            if ($messageId === null || ! is_int($version) || $version < 0) {
                return null;
            }

            $parsed[$messageId] = $version;
        }

        return $parsed;
    }

    private function predecessor(DiscordThread $thread, int $id): ?DiscordMessage
    {
        return $thread->messages()->where('id', '<', $id)->orderByDesc('id')->first();
    }
};
