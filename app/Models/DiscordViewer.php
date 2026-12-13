<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\DiscordViewerFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * A Discord user who can see the panel's channel. Written only by the Discord bot.
 *
 * @property int $discord_user_id
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'discord_viewers', key: 'discord_user_id', incrementing: false)]
final class DiscordViewer extends Model
{
    /** @use HasFactory<DiscordViewerFactory> */
    use HasFactory;

    public const CREATED_AT = null;

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'discord_user_id' => 'integer',
            'updated_at' => 'datetime',
        ];
    }
}
