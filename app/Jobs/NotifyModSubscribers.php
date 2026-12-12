<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Mod;
use App\Models\ModSubscription;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\Scopes\PublishedScope;
use App\Models\User;
use App\Notifications\ModUpdatesDigestNotification;
use App\Notifications\ModVersionReleasedNotification;
use App\Services\ModVersionBuildService;
use App\Support\HomepageSectionCache;
use App\Support\IgnoredContent;
use App\Support\VersionMatcher;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Notification;

/**
 * Tells a mod's subscribers when a new version goes public, or when a build its announcement didn't name does. A
 * sweep rather than an observer: scheduled and SPT-pinned versions, and builds for an SPT version not released yet, go
 * public with no event to hook. Each subscriber gets one on-site alert per released mod and per late build, and at
 * most one email digesting every release in this sweep.
 */
final class NotifyModSubscribers implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * A version first seen public this long after it actually went public is old news, typically a mod back from a
     * long hide.
     */
    private const int STALE_AFTER_DAYS = 7;

    /**
     * Expires the ShouldBeUnique lock after this many seconds, so a worker that dies mid-run cannot block every
     * later sweep forever.
     */
    public int $uniqueFor = 600;

    /**
     * Releases collected across the sweep, keyed by subscriber user ID, for the closing per-user email digest.
     *
     * @var array<int, list<array{mod_id: int, mod_name: string, mod_url: string, version: string, spt_version: string|null, spt_versions: list<string>, is_build: bool}>>
     */
    private array $releasesByUser = [];

    public function handle(): void
    {
        $this->releasesByUser = [];

        ModVersion::query()
            ->withoutGlobalScope(PublishedScope::class)
            ->whereNull('subscribers_notified_at')
            ->where(function (Builder $query): void {
                $query->publiclyVisible()->orWhere(function (Builder $legacy): void {
                    $legacy->legacyPubliclyVisible();
                });
            })
            ->with(['latestSptVersion', 'visibleBuilds.latestSptVersion'])
            ->get()
            ->reject(fn (ModVersion $version): bool => $version->isPinnedToUnpublishedSptVersion())
            ->groupBy('mod_id')
            ->each(function (Collection $versions, int $modId): void {
                $this->announce($modId, $versions);
            });

        $this->announceLateBuilds();

        $this->sendDigests();
    }

    /**
     * @param  Collection<int, ModVersion>  $versions
     */
    private function announce(int $modId, Collection $versions): void
    {
        // Row claims make a retry safe; ShouldBeUnique keeps concurrent runs from splitting one mod's versions
        // between them. toBase() keeps the claim from touching updated_at.
        $claimed = $versions->filter(fn (ModVersion $version): bool => ModVersion::query()
            ->withoutGlobalScope(PublishedScope::class)
            ->whereKey($version->id)
            ->whereNull('subscribers_notified_at')
            ->toBase()
            ->update(['subscribers_notified_at' => now()]) === 1);

        // The claim covers only the builds players can see. A hidden one (disabled, or for an unreleased SPT version)
        // announces on its own once it goes public.
        ModVersionBuild::query()
            ->whereKey($claimed->flatMap(fn (ModVersion $version): array => $version->visibleBuilds->modelKeys())->all())
            ->whereNull('subscribers_notified_at')
            ->toBase()
            ->update(['subscribers_notified_at' => now()]);

        $mod = Mod::query()->withoutGlobalScope(PublishedScope::class)->find($modId);
        if ($mod === null || $mod->disabled || ! $mod->isPublished()) {
            return;
        }

        $cutoff = now()->subDays(self::STALE_AFTER_DAYS);

        /** @var ModVersion|null $latest */
        $latest = $claimed
            ->filter(fn (ModVersion $version): bool => $this->wentPublicAt($version)?->isAfter($cutoff) === true)
            ->reduce(fn (?ModVersion $best, ModVersion $version): ModVersion => $best === null || VersionMatcher::isNewer($version->version, $best->version) ? $version : $best);

        if ($latest === null) {
            return;
        }

        $this->notifySubscribers($mod, ModVersionReleasedNotification::forVersion($mod, $latest));
    }

    /**
     * Announce the builds of an already-announced version that its announcement didn't name, once players can see
     * them: builds added later, and builds that were hidden at the claim, so a 5.0 build announces on SPT 5.0 release
     * day.
     */
    private function announceLateBuilds(): void
    {
        $builds = ModVersionBuild::query()
            ->whereNull('subscribers_notified_at')
            ->where('disabled', false)
            ->whereHas('latestSptVersion')
            ->whereHas('modVersion', fn (Builder $version): Builder => $version
                ->whereNotNull('subscribers_notified_at')
                ->publiclyVisible()
                ->whereHas('mod', fn (Builder $mod): Builder => $mod
                    ->withoutGlobalScope(PublishedScope::class)
                    ->where('disabled', false)
                    ->whereNotNull('published_at')
                    ->where('published_at', '<=', now())))
            ->with(['latestSptVersion', 'modVersion.mod'])
            ->orderBy('id')
            ->get()
            ->reject(fn (ModVersionBuild $build): bool => $build->modVersion->isPinnedToUnpublishedSptVersion());

        $cutoff = now()->subDays(self::STALE_AFTER_DAYS);
        $claimedAny = false;

        foreach ($builds as $build) {
            $claimed = ModVersionBuild::query()
                ->whereKey($build->id)
                ->whereNull('subscribers_notified_at')
                ->toBase()
                ->update(['subscribers_notified_at' => now()]) === 1;

            if (! $claimed) {
                continue;
            }

            $claimedAny = true;

            // An SPT release that makes the build public fires no model event, so the Updated sort moves here.
            resolve(ModVersionBuildService::class)->refreshLatestBuildAt($build->modVersion);

            if ($this->wentPublicAt($build)?->isAfter($cutoff) === true) {
                $this->notifySubscribers(
                    $build->modVersion->mod,
                    ModVersionReleasedNotification::forBuild($build->modVersion->mod, $build->modVersion, $build),
                );
            }
        }

        if ($claimedAny) {
            HomepageSectionCache::flushModSections();
        }
    }

    /**
     * Notify the mod's subscribers, leaving out its team, banned users and anyone ignoring it, and collect the release
     * for their digest.
     */
    private function notifySubscribers(Mod $mod, ModVersionReleasedNotification $notification): void
    {
        $releasers = $mod->collaborators()->pluck('users.id')->push($mod->owner_id)->filter()->all();

        User::query()
            ->whereIn('id', ModSubscription::query()->where('mod_id', $mod->id)->select('user_id'))
            ->whereNotIn('id', $releasers)
            ->whereNotIn('id', IgnoredContent::usersIgnoring($mod))
            ->whereDoesntHave('bans', function (Builder $query): void {
                $query->whereNull('expired_at')->orWhere('expired_at', '>', now());
            })
            ->chunkById(500, function (Collection $subscribers) use ($notification): void {
                Notification::send($subscribers, $notification);

                /** @var User $subscriber */
                foreach ($subscribers as $subscriber) {
                    $this->releasesByUser[$subscriber->id][] = $notification->release();
                }
            });
    }

    /**
     * The later of a release's own date (a version's publish date, a late build's upload) and the publish date of the
     * newest SPT version it covers. A version pinned to an SPT release, or a build for one, doesn't actually go public
     * until the SPT release does, which can be long after its own date.
     */
    private function wentPublicAt(ModVersion|ModVersionBuild $release): ?CarbonInterface
    {
        $ownDate = $release instanceof ModVersion ? $release->published_at : $release->created_at;
        $sptPublishDate = $release->latestSptVersion?->publish_date;

        return match (true) {
            $ownDate === null => $sptPublishDate,
            $sptPublishDate === null => $ownDate,
            $sptPublishDate->isAfter($ownDate) => $sptPublishDate,
            default => $ownDate,
        };
    }

    /**
     * Send the sweep's per-user email digest. via() decides whether mail actually goes out, so the preference is not
     * pre-filtered here.
     */
    private function sendDigests(): void
    {
        foreach (array_chunk(array_keys($this->releasesByUser), 500) as $ids) {
            $users = User::query()->whereIn('id', $ids)->get();

            /** @var User $user */
            foreach ($users as $user) {
                $user->notify(new ModUpdatesDigestNotification($this->releasesByUser[$user->id]));
            }
        }
    }
}
