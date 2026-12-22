<?php

declare(strict_types=1);

namespace App\Support\Discord;

use App\Models\DiscordMessage;
use App\Models\DiscordThread;
use App\Models\Mod;
use App\Services\DiscordPanelService;
use App\Support\Timezone;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;

final readonly class DiscordThreadReader
{
    public function __construct(private DiscordPanelService $panel) {}

    /**
     * @return Collection<int, DiscordMessage>
     */
    public function latest(DiscordThread $thread): Collection
    {
        return $this->messages($thread)
            ->orderByDesc('id')
            ->limit(config()->integer('discord-panel.page_size'))
            ->get()
            ->reverse()
            ->values();
    }

    /**
     * @return Collection<int, DiscordMessage>
     */
    public function before(DiscordThread $thread, int $beforeId): Collection
    {
        return $this->messages($thread)
            ->where('id', '<', $beforeId)
            ->orderByDesc('id')
            ->limit(config()->integer('discord-panel.page_size'))
            ->get()
            ->reverse()
            ->values();
    }

    public function find(DiscordThread $thread, int $id): ?DiscordMessage
    {
        return $this->messages($thread)->find($id);
    }

    /**
     * @param  array<int, int>  $versions  message ID => version the client has, or 0 to have it rendered again
     */
    public function reconcile(DiscordThread $thread, int $newestId, array $versions): ReconcileResult
    {
        $maxNew = config()->integer('discord-panel.reconcile_max_new');

        $newer = $this->messages($thread)->where('id', '>', $newestId)->orderBy('id')->limit($maxNew + 1)->get();

        if ($newer->count() > $maxNew) {
            return new ReconcileResult(reset: true, newer: new Collection, changed: new Collection, deletedIds: []);
        }

        $stored = $versions === []
            ? new EloquentCollection
            : $this->messages($thread)->whereIn('id', array_keys($versions))->orderBy('id')->get()->keyBy('id');

        return new ReconcileResult(
            reset: false,
            newer: $newer,
            changed: $stored->filter(fn (DiscordMessage $message): bool => $versions[$message->id] === 0 || $message->version !== $versions[$message->id])->values()->toBase(),
            deletedIds: array_values(array_map(
                fn (int $id): string => (string) $id,
                array_diff(array_keys($versions), $stored->keys()->all()),
            )),
        );
    }

    /**
     * @param  Collection<int, DiscordMessage>  $messages  oldest first
     * @param  DiscordMessage|null  $previous  the message shown just above the first one, for grouping and day dividers
     * @param  list<int>|null  $ownerIds  from ownerIds(), for callers that render more than once per request
     */
    public function render(Collection $messages, Mod $mod, DiscordThread $thread, ?DiscordMessage $previous, bool $atStart, ?array $ownerIds = null): string
    {
        return view('components.discord.message-list', [
            'messages' => $messages,
            'thread' => $thread,
            'previous' => $previous,
            'atStart' => $atStart,
            'ownerIds' => $ownerIds ?? $this->ownerIds($mod),
            'timezone' => Timezone::resolve(auth()->user()?->timezone),
        ])->render();
    }

    /**
     * The mod owner's Discord IDs, which earn the "Mod author" badge.
     *
     * @return list<int>
     */
    public function ownerIds(Mod $mod): array
    {
        return $mod->owner === null ? [] : array_values($this->panel->discordIds($mod->owner)->all());
    }

    /**
     * Reply previews only load messages from the same thread.
     *
     * @return HasMany<DiscordMessage, DiscordThread>
     */
    private function messages(DiscordThread $thread): HasMany
    {
        return $thread->messages()->with([
            'author',
            'replyTo' => fn (Relation $query) => $query->where('thread_id', $thread->id)->with('author'),
        ]);
    }
}
