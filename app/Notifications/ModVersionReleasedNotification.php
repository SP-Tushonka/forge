<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Contracts\Presentable;
use App\Enums\NotificationColorRole;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Support\DataTransferObjects\HeadlineSegment;
use App\Support\DataTransferObjects\NotificationPresentation;
use App\Traits\ThrottlesOutboundEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;
use ReflectionProperty;

/**
 * Tells a mod's subscribers, on-site, that a new version, or a build added to an announced version, is public. Carries
 * plain values so a queued send survives the mod being deleted before it runs. The per-sweep email digest is sent
 * separately by ModUpdatesDigestNotification.
 */
final class ModVersionReleasedNotification extends Notification implements Presentable, ShouldQueue
{
    use Queueable;
    use ThrottlesOutboundEmail;

    /**
     * @param  list<string>  $sptVersions  The labels of the version's visible builds, newest SPT first.
     */
    public function __construct(
        public int $modId,
        public string $modName,
        public string $modUrl,
        public string $version,
        public ?string $sptVersion,
        public array $sptVersions = [],
        public bool $isBuild = false,
    ) {}

    /**
     * Eager load the version's latestSptVersion and visibleBuilds.latestSptVersion.
     */
    public static function forVersion(Mod $mod, ModVersion $version): self
    {
        return new self(
            modId: $mod->id,
            modName: $mod->name,
            modUrl: $mod->detail_url,
            version: $version->version,
            sptVersion: $version->latestSptVersion?->version_formatted,
            sptVersions: array_values(ModVersionBuild::newestSptFirst($version->visibleBuilds)
                ->map(fn (ModVersionBuild $build): string => $build->label())
                ->all()),
        );
    }

    public static function forBuild(Mod $mod, ModVersion $version, ModVersionBuild $build): self
    {
        return new self(
            modId: $mod->id,
            modName: $mod->name,
            modUrl: $mod->detail_url,
            version: $version->version,
            sptVersion: $build->label(),
            isBuild: true,
        );
    }

    /**
     * The SPT versions a release names: every build's for a version with several builds, else its newest one.
     * Payloads stored before builds existed carry only spt_version.
     *
     * @param  array{spt_version?: string|null, spt_versions?: list<string>, ...}  $release
     */
    public static function sptSummary(array $release): ?string
    {
        $labels = $release['spt_versions'] ?? [];

        return count($labels) > 1 ? implode(', ', $labels) : ($release['spt_version'] ?? null);
    }

    public static function presentDatabaseNotification(DatabaseNotification $record): NotificationPresentation
    {
        /** @var array{mod_name?: string, mod_url?: string, version?: string, spt_version?: string|null, spt_versions?: list<string>, is_build?: bool} $data */
        $data = $record->data;

        $modName = Str::limit($data['mod_name'] ?? '', 40);
        $version = $data['version'] ?? '';

        if ($data['is_build'] ?? false) {
            $sptVersion = $data['spt_version'] ?? '';

            return new NotificationPresentation(
                iconName: 'bell-alert',
                iconColorRole: NotificationColorRole::Blue,
                headline: [
                    HeadlineSegment::strong($modName.' '.$version),
                    HeadlineSegment::muted(' '.__('is now available for').' '),
                    HeadlineSegment::accent($sptVersion),
                ],
                summary: __('now available for :spt', ['spt' => $sptVersion]),
                url: $data['mod_url'] ?? null,
            );
        }

        $sptVersion = self::sptSummary($data);

        return new NotificationPresentation(
            iconName: 'bell-alert',
            iconColorRole: NotificationColorRole::Blue,
            headline: [
                HeadlineSegment::strong($modName),
                HeadlineSegment::muted(' '.__('released').' '),
                HeadlineSegment::accent('v'.$version),
            ],
            summary: $sptVersion !== null ? __('new version for :spt', ['spt' => $sptVersion]) : __('new version'),
            url: $data['mod_url'] ?? null,
        );
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array{mod_id: int, mod_name: string, mod_url: string, version: string, spt_version: string|null, spt_versions: list<string>, is_build: bool}
     */
    public function release(): array
    {
        return [
            'mod_id' => $this->modId,
            'mod_name' => $this->modName,
            'mod_url' => $this->modUrl,
            'version' => $this->version,
            'spt_version' => $this->sptVersion,
            // A payload queued before builds existed unserializes with these two uninitialised.
            'spt_versions' => $this->isInitialized('sptVersions') ? $this->sptVersions : [],
            'is_build' => $this->isInitialized('isBuild') && $this->isBuild,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return $this->release();
    }

    private function isInitialized(string $property): bool
    {
        return new ReflectionProperty($this, $property)->isInitialized($this);
    }
}
