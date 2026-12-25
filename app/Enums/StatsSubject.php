<?php

declare(strict_types=1);

namespace App\Enums;

use App\Models\Addon;
use App\Models\AddonCountryDailyDownload;
use App\Models\AddonDailyStat;
use App\Models\AddonVersion;
use App\Models\AddonVersionDailyDownload;
use App\Models\Mod;
use App\Models\ModCountryDailyDownload;
use App\Models\ModDailyStat;
use App\Models\ModVersion;
use App\Models\ModVersionDailyDownload;

/**
 * What a stats row, report or sync run is about. Mods and addons share the stats code; this holds where they differ.
 */
enum StatsSubject: string
{
    case Mod = 'mod';
    case Addon = 'addon';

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
     * @return class-string<ModVersion>|class-string<AddonVersion>
     */
    public function versionModel(): string
    {
        return match ($this) {
            self::Mod => ModVersion::class,
            self::Addon => AddonVersion::class,
        };
    }

    /**
     * @return class-string<ModDailyStat>|class-string<AddonDailyStat>
     */
    public function dailyModel(): string
    {
        return match ($this) {
            self::Mod => ModDailyStat::class,
            self::Addon => AddonDailyStat::class,
        };
    }

    /**
     * @return class-string<ModVersionDailyDownload>|class-string<AddonVersionDailyDownload>
     */
    public function versionDailyModel(): string
    {
        return match ($this) {
            self::Mod => ModVersionDailyDownload::class,
            self::Addon => AddonVersionDailyDownload::class,
        };
    }

    /**
     * @return class-string<ModCountryDailyDownload>|class-string<AddonCountryDailyDownload>
     */
    public function countryDailyModel(): string
    {
        return match ($this) {
            self::Mod => ModCountryDailyDownload::class,
            self::Addon => AddonCountryDailyDownload::class,
        };
    }

    /**
     * @return literal-string
     */
    public function foreignKey(): string
    {
        return match ($this) {
            self::Mod => 'mod_id',
            self::Addon => 'addon_id',
        };
    }

    public function versionForeignKey(): string
    {
        return match ($this) {
            self::Mod => 'mod_version_id',
            self::Addon => 'addon_version_id',
        };
    }

    /**
     * @return literal-string
     */
    public function versionLabelColumn(): string
    {
        return match ($this) {
            self::Mod => 'version_labels',
            self::Addon => 'version_pre_release',
        };
    }

    public function endorsementTable(): string
    {
        return match ($this) {
            self::Mod => 'mod_endorsements',
            self::Addon => 'addon_endorsements',
        };
    }

    public function downloadEvent(): TrackingEventType
    {
        return match ($this) {
            self::Mod => TrackingEventType::MOD_DOWNLOAD,
            self::Addon => TrackingEventType::ADDON_DOWNLOAD,
        };
    }

    public function statsUrl(int $id, string $slug): string
    {
        return route($this->value.'.stats', [$this->value.'Id' => $id, 'slug' => $slug]);
    }
}
