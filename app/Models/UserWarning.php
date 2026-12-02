<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\UserWarningFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Override;

/**
 * @property int $id
 * @property int $user_id
 * @property int|null $issued_by_id
 * @property string $reason
 * @property string $user_message
 * @property int|null $ban_id
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read User $user
 * @property-read User|null $issuedBy
 * @property-read Ban|null $ban
 */
final class UserWarning extends Model
{
    /** @use HasFactory<UserWarningFactory> */
    use HasFactory;

    public const int LIFETIME_YEARS = 2;

    public static function banDurationFor(int $activeWarnings): ?string
    {
        return match (true) {
            $activeWarnings >= 4 => 'permanent',
            $activeWarnings === 3 => '30_days',
            $activeWarnings === 2 => '7_days',
            default => null,
        };
    }

    public static function banLength(string $duration): string
    {
        return match ($duration) {
            '7_days' => '7-day',
            '30_days' => '30-day',
            default => 'permanent',
        };
    }

    public static function banSpan(string $duration): string
    {
        return match ($duration) {
            '7_days' => 'for 7 days',
            '30_days' => 'for 30 days',
            default => 'permanently',
        };
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_id');
    }

    /**
     * @return BelongsTo<Ban, $this>
     */
    public function ban(): BelongsTo
    {
        return $this->belongsTo(Ban::class)->withTrashed();
    }

    #[Override]
    protected static function booted(): void
    {
        self::creating(function (self $warning): void {
            $warning->expires_at ??= now()->addYears(self::LIFETIME_YEARS);
        });
    }

    /**
     * @param  Builder<UserWarning>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('expires_at', '>', now());
    }

    /**
     * @param  Builder<UserWarning>  $query
     */
    #[Scope]
    protected function expired(Builder $query): void
    {
        $query->where('expires_at', '<=', now());
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'issued_by_id' => 'integer',
            'ban_id' => 'integer',
            'expires_at' => 'datetime',
        ];
    }
}
