<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\DiscordThreadFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Override;

/**
 * Written only by the Discord bot.
 *
 * @property int $id
 * @property string $name
 * @property int|null $owner_discord_id
 * @property bool $has_starter_message
 * @property bool $archived
 * @property bool $locked
 * @property CarbonImmutable|null $backfilled_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Collection<int, DiscordMessage> $messages
 */
#[Table(name: 'discord_threads', incrementing: false)]
final class DiscordThread extends Model
{
    /** @use HasFactory<DiscordThreadFactory> */
    use HasFactory;

    /**
     * @return HasMany<DiscordMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(DiscordMessage::class, 'thread_id');
    }

    public function url(): string
    {
        return 'https://discord.com/channels/'.config()->string('discord-panel.guild_id').'/'.$this->id;
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'owner_discord_id' => 'integer',
            'has_starter_message' => 'boolean',
            'archived' => 'boolean',
            'locked' => 'boolean',
            'backfilled_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
