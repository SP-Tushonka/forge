<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Scopes\PublishedScope;
use Carbon\CarbonImmutable;
use Database\Factories\CommentBanFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Override;

/**
 * @property int $id
 * @property string $bannable_type
 * @property int $bannable_id
 * @property int $user_id
 * @property int|null $banned_by
 * @property string|null $reason
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Mod|Addon $bannable
 * @property-read User $user
 * @property-read User|null $bannedBy
 */
final class CommentBan extends Model
{
    /** @use HasFactory<CommentBanFactory> */
    use HasFactory;

    /**
     * @return MorphTo<Model, $this>
     */
    public function bannable(): MorphTo
    {
        return $this->morphTo()->withoutGlobalScope(PublishedScope::class);
    }

    /**
     * The banned member.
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
    public function bannedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'banned_by');
    }

    /**
     * @param  Builder<CommentBan>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where(fn (Builder $q): Builder => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'bannable_id' => 'integer',
            'user_id' => 'integer',
            'banned_by' => 'integer',
            'expires_at' => 'datetime',
        ];
    }
}
