<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\DiscordMessageFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Override;

/**
 * Written only by the Discord bot. IDs inside the JSON columns are strings.
 *
 * @property int $id
 * @property int $thread_id
 * @property int $author_id
 * @property int $type
 * @property string $content
 * @property array<string, string>|null $mentions
 * @property list<array<string, mixed>>|null $attachments
 * @property list<array<string, mixed>>|null $embeds
 * @property list<array<string, mixed>>|null $reactions
 * @property int|null $reply_to_id
 * @property CarbonImmutable|null $edited_at
 * @property CarbonImmutable $created_at
 * @property string $content_hash
 * @property int $version
 * @property-read DiscordAuthor|null $author
 * @property-read DiscordMessage|null $replyTo
 */
#[Table(name: 'discord_messages', incrementing: false)]
final class DiscordMessage extends Model
{
    /** @use HasFactory<DiscordMessageFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /**
     * @return BelongsTo<DiscordAuthor, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(DiscordAuthor::class, 'author_id');
    }

    /**
     * @return BelongsTo<DiscordMessage, $this>
     */
    public function replyTo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reply_to_id');
    }

    public function url(): string
    {
        return 'https://discord.com/channels/'.config()->string('discord-panel.guild_id').'/'.$this->thread_id.'/'.$this->id;
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'thread_id' => 'integer',
            'author_id' => 'integer',
            'type' => 'integer',
            'mentions' => 'array',
            'attachments' => 'array',
            'embeds' => 'array',
            'reactions' => 'array',
            'reply_to_id' => 'integer',
            'edited_at' => 'datetime',
            'created_at' => 'datetime',
            'version' => 'integer',
        ];
    }
}
