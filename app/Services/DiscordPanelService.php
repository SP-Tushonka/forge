<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\DiscordPanelAccess;
use App\Enums\ModDiscordThreadStatus;
use App\Models\DiscordBotStatus;
use App\Models\DiscordThread;
use App\Models\DiscordViewer;
use App\Models\Mod;
use App\Models\ModDiscordThread;
use App\Models\User;
use App\Support\Discord\Snowflake;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

final class DiscordPanelService
{
    public function enabled(): bool
    {
        return (bool) config('discord-panel.enabled');
    }

    /**
     * @return Collection<int, int>
     */
    public function discordIds(User $user): Collection
    {
        $ids = [];

        foreach ($user->oAuthConnections()->where('provider', 'discord')->pluck('provider_id') as $providerId) {
            $id = Snowflake::parse(is_int($providerId) ? (string) $providerId : $providerId);

            if ($id !== null) {
                $ids[] = $id;
            }
        }

        return collect($ids);
    }

    public function isViewer(User $user): bool
    {
        $ids = $this->discordIds($user);

        return $ids->isNotEmpty() && DiscordViewer::query()->whereIn('discord_user_id', $ids->all())->exists();
    }

    public function botHealthy(): bool
    {
        // The bot writes beat_at in UTC, but MySQL hands a TIMESTAMP back in the session time zone, which this app
        // leaves at the server's default. Epoch seconds depend on neither.
        $epoch = match ((new DiscordBotStatus)->getConnection()->getDriverName()) {
            'mysql', 'mariadb' => 'UNIX_TIMESTAMP(beat_at)',
            'pgsql' => 'EXTRACT(EPOCH FROM beat_at)',
            default => "strftime('%s', beat_at)",
        };

        $beatAt = DiscordBotStatus::query()
            ->whereKey(1)
            ->where('state', 'ok')
            ->toBase()
            ->selectRaw($epoch.' as beat_at_epoch')
            ->value('beat_at_epoch');

        return is_numeric($beatAt)
            && (int) $beatAt >= now()->subSeconds(config()->integer('discord-panel.heartbeat_stale_seconds'))->getTimestamp();
    }

    public function servableThread(Mod $mod): ?DiscordThread
    {
        return $mod->approvedDiscordThread?->thread;
    }

    public function access(?User $user, Mod $mod): DiscordPanelAccess
    {
        if (! $this->enabled() || ! $this->servableThread($mod) instanceof DiscordThread) {
            return DiscordPanelAccess::Hidden;
        }

        if (! $this->botHealthy()) {
            return DiscordPanelAccess::Unavailable;
        }

        if (! $user instanceof User) {
            return DiscordPanelAccess::Guest;
        }

        if ($this->discordIds($user)->isEmpty()) {
            return DiscordPanelAccess::NotLinked;
        }

        return $this->isViewer($user) ? DiscordPanelAccess::Viewer : DiscordPanelAccess::NotViewer;
    }

    public function canSubscribe(User $user, string $threadId): bool
    {
        $id = Snowflake::parse($threadId);

        if ($id === null || ! $this->enabled() || ! $this->botHealthy() || ! $this->isViewer($user)) {
            return false;
        }

        return ModDiscordThread::query()
            ->where('discord_thread_id', $id)
            ->where('status', ModDiscordThreadStatus::Approved)
            ->whereHas('thread')
            ->with('mod')
            ->get()
            ->contains(fn (ModDiscordThread $row): bool => Gate::forUser($user)->allows('view', $row->mod));
    }
}
