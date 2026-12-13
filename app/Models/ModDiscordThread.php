<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ModDiscordThreadStatus;
use Carbon\CarbonImmutable;
use Database\Factories\ModDiscordThreadFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Override;

/**
 * @property int $id
 * @property int $mod_id
 * @property int $discord_thread_id
 * @property ModDiscordThreadStatus $status
 * @property int|null $requested_by_user_id
 * @property int|null $reviewed_by_user_id
 * @property CarbonImmutable|null $reviewed_at
 * @property string|null $reason
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Mod $mod
 * @property-read User|null $requestedBy
 * @property-read User|null $reviewedBy
 * @property-read DiscordThread|null $thread
 */
#[Table(name: 'mod_discord_threads')]
final class ModDiscordThread extends Model
{
    /** @use HasFactory<ModDiscordThreadFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Mod, $this>
     */
    public function mod(): BelongsTo
    {
        return $this->belongsTo(Mod::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    /**
     * @return BelongsTo<DiscordThread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(DiscordThread::class, 'discord_thread_id');
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'mod_id' => 'integer',
            'discord_thread_id' => 'integer',
            'status' => ModDiscordThreadStatus::class,
            'requested_by_user_id' => 'integer',
            'reviewed_by_user_id' => 'integer',
            'reviewed_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
