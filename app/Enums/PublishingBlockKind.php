<?php

declare(strict_types=1);

namespace App\Enums;

use App\Models\Addon;
use App\Models\Mod;
use App\Models\Scopes\PublishedScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * What a publishing block covers.
 */
enum PublishingBlockKind: string
{
    case Mod = 'mod';
    case Addon = 'addon';

    public static function for(Mod|Addon $subject): self
    {
        return $subject instanceof Mod ? self::Mod : self::Addon;
    }

    /**
     * @return class-string<Mod>|class-string<Addon>
     */
    public function model(): string
    {
        return match ($this) {
            self::Mod => Mod::class,
            self::Addon => Addon::class,
        };
    }

    /**
     * @return Builder<Mod>|Builder<Addon>
     */
    public function unscopedQuery(): Builder
    {
        return $this->model()::query()->withoutGlobalScope(PublishedScope::class);
    }

    /**
     * Everything of this kind the user owns, published or not.
     *
     * @return Builder<Mod>|Builder<Addon>
     */
    public function ownedBy(User $owner): Builder
    {
        return $this->unscopedQuery()->where('owner_id', $owner->id);
    }

    public function blockEvent(): TrackingEventType
    {
        return match ($this) {
            self::Mod => TrackingEventType::USER_MOD_BLOCK,
            self::Addon => TrackingEventType::USER_ADDON_BLOCK,
        };
    }

    public function unblockEvent(): TrackingEventType
    {
        return match ($this) {
            self::Mod => TrackingEventType::USER_MOD_UNBLOCK,
            self::Addon => TrackingEventType::USER_ADDON_UNBLOCK,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Mod => __('Mods'),
            self::Addon => __('Addons'),
        };
    }

    public function noun(int $count = 2): string
    {
        return $count === 1 ? $this->value : $this->value.'s';
    }

    public function blockedMemberMessage(): string
    {
        return __("You're blocked from :subjects. Your Moderator chat has the details.", ['subjects' => $this->noun()]);
    }
}
