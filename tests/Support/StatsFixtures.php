<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\TrackingEventType;
use App\Models\AddonVersion;
use App\Models\ModVersion;
use Illuminate\Support\Facades\DB;

/**
 * Shared stats test helpers. Pest test files share one global namespace, so these live on a class rather than as
 * file-level functions that could collide.
 */
final class StatsFixtures
{
    /**
     * Record download events the way the download controllers' tracking would, without the factory's side models. Without
     * an SPT line the event is shaped like one recorded before the builds release, and without a minor line like one
     * recorded before the site stats release.
     */
    public static function download(ModVersion|AddonVersion $version, string $at, ?string $country = 'US', int $times = 1, ?int $sptLine = null, ?int $minorLine = null, ?int $buildId = null): void
    {
        $data = array_filter([
            'build_id' => $buildId ?? ($sptLine === null ? null : 1),
            'spt_line' => $sptLine,
            'spt_minor_line' => $minorLine,
        ], is_int(...));

        DB::table('tracking_events')->insert(array_fill(0, $times, [
            'event_name' => ($version instanceof AddonVersion ? TrackingEventType::ADDON_DOWNLOAD : TrackingEventType::MOD_DOWNLOAD)->value,
            'visitable_type' => $version->getMorphClass(),
            'visitable_id' => $version->id,
            'country_code' => $country,
            'event_data' => $data === [] ? null : json_encode($data),
            'is_moderation_action' => false,
            'created_at' => $at,
            'updated_at' => $at,
        ]));
    }

    /**
     * A Cloudflare GraphQL response body carrying the given request groups.
     *
     * @param  list<array<string, mixed>>  $groups
     * @return array<string, mixed>
     */
    public static function cloudflareGroups(array $groups): array
    {
        return ['data' => ['viewer' => ['zones' => [['httpRequestsAdaptiveGroups' => $groups]]]]];
    }

    /**
     * One request group of HTML page loads for a path. With an interval of 10, Cloudflare read one in ten of them.
     *
     * @return array<string, mixed>
     */
    public static function pageViews(string $path, int $count, string $bot = '', int $interval = 1): array
    {
        return ['count' => $count, 'avg' => ['sampleInterval' => $interval], 'dimensions' => ['clientRequestPath' => $path, 'verifiedBotCategory' => $bot]];
    }
}
