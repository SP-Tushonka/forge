<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PublishingBlockKind;
use Carbon\CarbonImmutable;
use Database\Factories\PublishingBlockFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Override;

/**
 * Staff's block on a member publishing mods or addons. It stands until lifted, which deletes the row.
 *
 * @property int $id
 * @property int $user_id
 * @property PublishingBlockKind $kind
 * @property int|null $blocked_by_id
 * @property string $reason
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read User $user
 * @property-read User|null $blockedBy
 */
final class PublishingBlock extends Model
{
    /** @use HasFactory<PublishingBlockFactory> */
    use HasFactory;

    /**
     * The blocked member.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function blockedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'blocked_by_id');
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'kind' => PublishingBlockKind::class,
            'blocked_by_id' => 'integer',
        ];
    }
}
