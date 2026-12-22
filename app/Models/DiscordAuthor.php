<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\DiscordAuthorFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * Written only by the Discord bot.
 *
 * @property int $id
 * @property string $display_name
 * @property string|null $avatar Full CDN URL
 * @property int|null $color
 * @property int|null $color_secondary
 * @property int|null $color_tertiary Only set on holographic roles
 * @property string|null $role_icon Full CDN URL
 * @property string|null $role_icon_emoji
 * @property string|null $role_icon_name
 * @property bool $is_bot
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'discord_authors', incrementing: false)]
final class DiscordAuthor extends Model
{
    /** @use HasFactory<DiscordAuthorFactory> */
    use HasFactory;

    public const CREATED_AT = null;

    public function nameStyle(): ?string
    {
        if ($this->color === null) {
            return null;
        }

        $primary = sprintf('#%06x', $this->color & 0xFFFFFF);

        if ($this->color_secondary === null) {
            return 'color: '.$primary;
        }

        $secondary = sprintf('#%06x', $this->color_secondary & 0xFFFFFF);
        $tertiary = $this->color_tertiary === null ? '' : sprintf(', #%06x', $this->color_tertiary & 0xFFFFFF);

        return sprintf('background-image: linear-gradient(90deg, %s, %s%s); -webkit-background-clip: text; background-clip: text; color: transparent', $primary, $secondary, $tertiary);
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'color' => 'integer',
            'color_secondary' => 'integer',
            'color_tertiary' => 'integer',
            'is_bot' => 'boolean',
            'updated_at' => 'datetime',
        ];
    }
}
