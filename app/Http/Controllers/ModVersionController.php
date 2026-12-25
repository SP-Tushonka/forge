<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\TrackingEventType;
use App\Facades\Track;
use App\Models\ModUserDownload;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\Scopes\PublishedScope;
use App\Models\User;
use App\Support\SpeculativeRequest;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;

final class ModVersionController extends Controller
{
    public function show(Request $request, int $modId, string $slug, string $version, ?int $buildId = null): RedirectResponse
    {
        $build = $buildId === null
            ? $this->defaultBuild($modId, $slug, $version)
            : $this->requestedBuild($buildId, $modId, $slug, $version);

        $modVersion = $build->modVersion;

        Gate::authorize('download', $build);

        // A prefetch is the browser guessing, not the visitor downloading. The link is external, so the cross-origin
        // redirect discards the speculation and the real click returns here to be counted exactly once.
        if (SpeculativeRequest::isPrefetch($request)) {
            return redirect($build->link, 307);
        }

        // Rate limit the downloads to 5 per minute.
        $rateIdentifier = $request->user()?->id ?: $request->session()->getId();
        $rateKey = sprintf('mod.version.download.%s.%d', $rateIdentifier, $modId);
        abort_if(RateLimiter::tooManyAttempts($rateKey, maxAttempts: 5), 429);

        // Track the download event.
        $build->loadMissing('sptVersions');
        Track::event(TrackingEventType::MOD_DOWNLOAD, $modVersion, [
            'build_id' => $build->id,
            'spt_line' => $build->sptLine(),
            'spt_minor_line' => $build->sptMinorLine(),
        ]);

        // Increment downloads counts in the background.
        defer(fn () => $build->incrementDownloads());

        $user = $request->user();
        if ($user instanceof User) {
            defer(fn () => ModUserDownload::record($user, $modVersion));
        }

        // Increment the rate limiter.
        RateLimiter::increment($rateKey);

        // Redirect to the download link, using a 307 status code to prevent browsers from caching.
        return redirect($build->link, 307);
    }

    private function defaultBuild(int $modId, string $slug, string $version): ModVersionBuild
    {
        $modVersion = ModVersion::query()
            ->withoutGlobalScope(PublishedScope::class)
            ->join('mods', 'mod_versions.mod_id', '=', 'mods.id')
            ->where('mod_versions.mod_id', $modId)
            ->where('mod_versions.version', $version)
            ->where('mods.slug', $slug)
            ->select('mod_versions.*')
            ->with(['mod' => fn (Relation $query): Relation => $query->withoutGlobalScope(PublishedScope::class)])
            ->firstOrFail();

        // A default build the viewer can't see (unreleased SPT only) is never served while a visible one exists.
        $build = $modVersion->visibleBuilds()->first() ?? $modVersion->defaultBuild;
        abort_if($build === null, 404);

        return $build->setRelation('modVersion', $modVersion);
    }

    private function requestedBuild(int $buildId, int $modId, string $slug, string $version): ModVersionBuild
    {
        $build = ModVersionBuild::with(['modVersion.mod' => fn (Relation $query): Relation => $query->withoutGlobalScope(PublishedScope::class)])
            ->findOrFail($buildId);

        $modVersion = $build->modVersion;
        abort_unless(
            $modVersion->mod_id === $modId && $modVersion->mod->slug === $slug && $modVersion->version === $version,
            404,
        );

        return $build;
    }
}
