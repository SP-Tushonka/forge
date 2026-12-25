<?php

declare(strict_types=1);

use App\Enums\TrackingEventType;
use App\Http\Middleware\IssueFilesPass;
use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\Scopes\PublishedScope;
use App\Models\SptVersion;
use App\Models\TrackingEvent;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Create a publicly visible mod with a published version pinned to a known SPT version so the addon download route
 * resolves the parent mod as publicly visible.
 *
 * @param  array<string, mixed>  $modAttributes
 */
function createVisibleModForDownload(array $modAttributes = [], ?User $owner = null): Mod
{
    $sptVersion = SptVersion::query()->firstOrCreate(
        ['version' => '3.9.0'],
        SptVersion::factory()->make(['version' => '3.9.0'])->toArray(),
    );

    $factory = Mod::factory();
    if ($owner instanceof User) {
        $factory = $factory->for($owner, 'owner');
    }

    $mod = $factory->create($modAttributes);

    $modVersion = ModVersion::factory()->create([
        'mod_id' => $mod->id,
        'published_at' => now()->subDay(),
        'spt_version_constraint' => '>=3.0.0',
    ]);
    $modVersion->sptVersions()->sync($sptVersion->id);

    return $mod;
}

describe('download', function (): void {
    it('gives no files pass on download links, which mod managers follow', function (): void {
        config()->set('services.cloudflare.files_pass_secret', 'mysecrettoken');
        $addon = Addon::factory()->for(createVisibleModForDownload())->published()->withVersions(1)->create();
        $version = $addon->latestVersion;

        $this->get(route('addon.version.download', [$addon->id, $addon->slug, $version->version]))
            ->assertRedirect($version->link)
            ->assertCookieMissing(IssueFilesPass::COOKIE);
    });

    it('redirects to the external link on download', function (): void {
        $mod = createVisibleModForDownload();
        $addon = Addon::factory()->for($mod)->published()->withVersions(1)->create();
        $version = $addon->latestVersion;

        $response = $this->get(route('addon.version.download', [
            'addon' => $addon->id,
            'slug' => $addon->slug,
            'version' => $version->version,
        ]));

        $response->assertRedirect($version->link);
    });

    it('handles a download request for a published addon version', function (): void {
        $mod = createVisibleModForDownload();
        $addon = Addon::factory()->for($mod)->published()->withVersions(1)->create([
            'downloads' => 0,
        ]);
        $version = $addon->latestVersion;

        $response = $this->get(route('addon.version.download', [
            'addon' => $addon->id,
            'slug' => $addon->slug,
            'version' => $version->version,
        ]));

        // The download count is incremented asynchronously via a queued job, so the request only needs to resolve to
        // the external link redirect here.
        $response->assertRedirect($version->link);
    });

    it('does not record a speculative prefetch as a download', function (): void {
        // The counter and the tracking event are both written through defer(), so run them inline to assert on them.
        $this->withoutDefer();

        $user = User::factory()->create();
        $mod = createVisibleModForDownload();
        $addon = Addon::factory()->for($mod)->published()->withVersions(1)->create();
        $version = $addon->latestVersion;
        $version->update(['downloads' => 0]);

        $this->actingAs($user)
            ->get(route('addon.version.download', [
                'addon' => $addon->id,
                'slug' => $addon->slug,
                'version' => $version->version,
            ]), ['Sec-Purpose' => 'prefetch'])
            ->assertRedirect($version->link);

        expect($version->refresh()->downloads)->toBe(0)
            ->and(TrackingEvent::query()
                ->where('event_name', TrackingEventType::ADDON_DOWNLOAD->value)
                ->where('visitable_id', $version->id)
                ->exists())->toBeFalse()
            ->and(RateLimiter::attempts(sprintf('addon.version.download.%s.%d', $user->id, $addon->id)))->toBe(0);
    });

    it('stores the SPT line on the tracking event, counting parent versions the visitor cannot see', function (): void {
        $this->withoutDefer();

        SptVersion::factory()->create(['version' => '4.0.0']);
        SptVersion::factory()->create(['version' => '4.1.0']);
        $mod = Mod::factory()->create();
        ModVersion::factory()->for($mod)->create(['spt_version_constraint' => '~4.0.0', 'published_at' => now()->subDay()]);
        ModVersion::factory()->for($mod)->create(['spt_version_constraint' => '~4.1.0', 'published_at' => now()->addDay()]);
        $addon = Addon::factory()->for($mod)->published()->create();
        $version = AddonVersion::factory()->for($addon)->create(['mod_version_constraint' => '>=0.0.0']);

        $this->get(route('addon.version.download', [$addon->id, $addon->slug, $version->version]))
            ->assertRedirect($version->link);

        $event = TrackingEvent::query()->where('event_name', TrackingEventType::ADDON_DOWNLOAD->value)->sole();
        expect($event->visitable_id)->toBe($version->id)
            ->and($event->event_data)->toMatchArray(['spt_minor_line' => 4001]);
    });

    it('forbids downloading a version of an unpublished addon', function (bool $signedIn): void {
        $this->withoutDefer();

        $addon = Addon::factory()->unpublished()->create();
        $version = AddonVersion::factory()->for($addon)->create(['downloads' => 0]);

        if ($signedIn) {
            $this->actingAs(User::factory()->create());
        }

        $this->get(route('addon.version.download', [$addon->id, $addon->slug, $version->version]))
            ->assertForbidden();

        expect($version->refresh()->downloads)->toBe(0)
            ->and(TrackingEvent::query()
                ->where('event_name', TrackingEventType::ADDON_DOWNLOAD->value)
                ->exists())->toBeFalse();
    })->with([
        'guest' => false,
        'other member' => true,
    ]);

    it('forbids downloading a version of a scheduled addon', function (): void {
        $addon = Addon::factory()->create(['published_at' => now()->addDay()]);
        $version = AddonVersion::factory()->for($addon)->create();

        $this->get(route('addon.version.download', [$addon->id, $addon->slug, $version->version]))
            ->assertForbidden();
    });

    it('lets the owner, a teammate and a moderator download a version of an unpublished addon', function (string $role): void {
        $this->withoutDefer();

        $addon = Addon::factory()->unpublished()->create();
        $version = AddonVersion::factory()->for($addon)->create(['downloads' => 0]);

        $user = match ($role) {
            'owner' => $addon->owner()->firstOrFail(),
            'teammate' => tap(User::factory()->create(), fn (User $teammate) => $addon->addCollaborator($teammate)),
            default => User::factory()->moderator()->create(),
        };

        $this->actingAs($user)
            ->get(route('addon.version.download', [$addon->id, $addon->slug, $version->version]))
            ->assertRedirect($version->link);

        expect($version->refresh()->downloads)->toBe(1);
    })->with(['owner', 'teammate', 'moderator']);

    it("lets the addon's team download a disabled version and a version of a disabled addon", function (string $role, string $disabled): void {
        $addon = Addon::factory()->published()->create(['disabled' => $disabled === 'addon']);
        $version = AddonVersion::factory()->for($addon)->create(['disabled' => $disabled === 'version']);

        $user = $role === 'owner'
            ? $addon->owner()->firstOrFail()
            : tap(User::factory()->create(), fn (User $teammate) => $addon->addCollaborator($teammate));

        $this->actingAs($user)
            ->get(route('addon.version.download', [$addon->id, $addon->slug, $version->version]))
            ->assertRedirect($version->link);
    })->with(['owner', 'teammate'])->with(['version', 'addon']);

    it('still serves an addon whose parent mod is unpublished', function (): void {
        $mod = Mod::factory()->create(['published_at' => null]);
        $addon = Addon::factory()->for($mod)->published()->create();
        $version = AddonVersion::factory()->for($addon)->create();

        $this->get(route('addon.version.download', [$addon->id, $addon->slug, $version->version]))
            ->assertRedirect($version->link);
    });

    it('counts a download when the addon is hidden from the current queries', function (): void {
        $addon = Addon::factory()->unpublished()->create();
        $version = AddonVersion::factory()->for($addon)->create(['downloads' => 0]);

        $version->incrementDownloads();

        expect(Addon::query()->withoutGlobalScope(PublishedScope::class)->findOrFail($addon->id)->downloads)->toBe(1);
    });
});
