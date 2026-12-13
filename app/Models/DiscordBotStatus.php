<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\DiscordBotStatusFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * Single row (id 1) the Discord bot updates with its heartbeat.
 *
 * @property int $id
 * @property CarbonImmutable|null $beat_at
 * @property string $state ok or misconfigured
 * @property string|null $detail
 */
#[Table(name: 'discord_bot_status', incrementing: false, timestamps: false)]
final class DiscordBotStatus extends Model
{
    /** @use HasFactory<DiscordBotStatusFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'beat_at' => 'datetime',
        ];
    }
}
