<?php

declare(strict_types=1);

use App\Enums\TrackingEventType;
use App\Http\Middleware\IssueFilesPass;
use App\Models\Mod;
use App\Models\ModUserDownload;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\SptVersion;
use App\Models\TrackingEvent;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function (): void {
    // The counter and the tracking event are both written through defer(), so run them inline to assert on them.
    $this->withoutDefer();
});

/**
 * Create a published version of a published mod, which is all the download gate requires of a guest.
 */
function createDownloadableModVersion(): ModVersion
{
    $mod = Mod::factory()->create(['published_at' => now()->subDay()]);

    return ModVersion::factory()->create([
        'mod_id' => $mod->id,
        'published_at' => now()->subDay(),
        'downloads' => 0,
    ]);
}

/**
 * The rate limiter key the controller builds, keyed by user id once authenticated.
 */
function modDownloadRateKey(User $user, ModVersion $version): string
{
    return sprintf('mod.version.download.%s.%d', $user->id, $version->mod_id);
}

function modDownloadWasTracked(ModVersion $version): bool
{
    return TrackingEvent::query()
        ->where('event_name', TrackingEventType::MOD_DOWNLOAD->value)
        ->where('visitable_id', $version->id)
        ->exists();
}

describe('download', function (): void {
    it('records a genuine download', function (): void {
        $user = User::factory()->create();
        $version = createDownloadableModVersion();

        $this->actingAs($user)
            ->get(route('mod.version.download', [$version->mod_id, $version->mod->slug, $version->version]))
            ->assertRedirect($version->link);

        expect($version->refresh()->downloads)->toBe(1)
            ->and(modDownloadWasTracked($version))->toBeTrue()
            ->and(RateLimiter::attempts(modDownloadRateKey($user, $version)))->toBe(1);
    });

    it('does not record a speculative prefetch as a download', function (): void {
        $user = User::factory()->create();
        $version = createDownloadableModVersion();

        $this->actingAs($user)
            ->get(
                route('mod.version.download', [$version->mod_id, $version->mod->slug, $version->version]),
                ['Sec-Purpose' => 'prefetch'],
            )
            ->assertRedirect($version->link);

        expect($version->refresh()->downloads)->toBe(0)
            ->and(modDownloadWasTracked($version))->toBeFalse()
            ->and(RateLimiter::attempts(modDownloadRateKey($user, $version)))->toBe(0);
    });

    it('still enforces the download gate on a prefetch', function (): void {
        $mod = Mod::factory()->create(['published_at' => null]);
        $version = ModVersion::factory()->create([
            'mod_id' => $mod->id,
            'published_at' => now()->subDay(),
        ]);

        $this->get(
            route('mod.version.download', [$mod->id, $mod->slug, $version->version]),
            ['Sec-Purpose' => 'prefetch'],
        )->assertForbidden();
    });
});

/**
 * The four-segment download URL of a build, built by hand so the version and mod can be mismatched on purpose.
 */
function buildDownloadUrl(ModVersion $version, ModVersionBuild $build, ?Mod $mod = null): string
{
    $mod ??= $version->mod;

    return route('mod.version.build.download', [$mod->id, $mod->slug, $version->version, $build->id]);
}

it('gives no files pass on download links, which mod managers follow', function (): void {
    config()->set('services.cloudflare.files_pass_secret', 'mysecrettoken');
    $version = createDownloadableModVersion();

    $this->get(route('mod.version.download', [$version->mod_id, $version->mod->slug, $version->version]))
        ->assertRedirect($version->link)
        ->assertCookieMissing(IssueFilesPass::COOKIE);

    $build = $version->builds()->sole();
    $this->get(buildDownloadUrl($version, $build))
        ->assertRedirect($build->link)
        ->assertCookieMissing(IssueFilesPass::COOKIE);
});

describe('builds', function (): void {
    it('serves the default build on the old three-segment URL', function (): void {
        $version = createDownloadableModVersion();
        $default = $version->builds()->sole();
        $default->update(['link' => 'https://example.com/default.7z']);

        $this->get(route('mod.version.download', [$version->mod_id, $version->mod->slug, $version->version]))
            ->assertRedirect('https://example.com/default.7z');

        expect($default->refresh()->downloads)->toBe(1)
            ->and($version->refresh()->downloads)->toBe(1);
    });

    it('serves the requested build on the four-segment URL', function (): void {
        $version = createDownloadableModVersion();
        $other = ModVersionBuild::factory()->for($version, 'modVersion')->create(['link' => 'https://example.com/other.7z']);

        $this->get(buildDownloadUrl($version, $other))->assertRedirect('https://example.com/other.7z');

        expect($other->refresh()->downloads)->toBe(1)
            ->and($version->builds()->first()->downloads)->toBe(0)
            ->and($version->refresh()->downloads)->toBe(1);
    });

    it('keeps serving the first build on the old URL after newer builds are added', function (): void {
        $version = createDownloadableModVersion();
        $first = $version->builds()->sole();
        $first->update(['link' => 'https://example.com/first.7z']);
        ModVersionBuild::factory()->for($version, 'modVersion')->create(['link' => 'https://example.com/newer.7z']);

        $this->get(route('mod.version.download', [$version->mod_id, $version->mod->slug, $version->version]))
            ->assertRedirect('https://example.com/first.7z');

        expect($first->refresh()->downloads)->toBe(1);
    });

    it('serves the requested build when two versions of one mod share the same version string', function (): void {
        $first = createDownloadableModVersion();
        $second = ModVersion::factory()->create([
            'mod_id' => $first->mod_id,
            'version' => $first->version,
            'published_at' => now()->subDay(),
            'downloads' => 0,
        ]);
        $firstBuild = $first->builds()->sole();
        $secondBuild = $second->builds()->sole();
        $firstBuild->update(['link' => 'https://example.com/first.7z']);
        $secondBuild->update(['link' => 'https://example.com/second.7z']);

        $this->get(buildDownloadUrl($second, $secondBuild))->assertRedirect('https://example.com/second.7z');

        expect($secondBuild->refresh()->downloads)->toBe(1)
            ->and($firstBuild->refresh()->downloads)->toBe(0);

        $this->get(buildDownloadUrl($first, $firstBuild))->assertRedirect('https://example.com/first.7z');

        expect($firstBuild->refresh()->downloads)->toBe(1)
            ->and($secondBuild->refresh()->downloads)->toBe(1)
            ->and($first->refresh()->downloads)->toBe(1)
            ->and($second->refresh()->downloads)->toBe(1);
    });

    it('refuses a disabled build and returns 404 for a build of another mod or version', function (): void {
        $version = createDownloadableModVersion();
        $first = $version->builds()->sole();
        $disabled = ModVersionBuild::factory()->for($version, 'modVersion')->disabled()->create();
        $stranger = createDownloadableModVersion();
        $otherVersion = ModVersion::factory()->create([
            'mod_id' => $version->mod_id,
            'version' => '98.0.0',
            'published_at' => now()->subDay(),
        ]);

        $this->get(buildDownloadUrl($version, $disabled))->assertForbidden();
        $this->get(buildDownloadUrl($version, $stranger->builds()->sole()))->assertNotFound();
        $this->get(buildDownloadUrl($stranger, $first, $stranger->mod))->assertNotFound();
        $this->get(buildDownloadUrl($otherVersion, $first))->assertNotFound();
    });

    it('falls through to the next enabled build when the first is disabled', function (): void {
        $version = createDownloadableModVersion();
        $version->builds()->sole()->update(['disabled' => true]);
        $next = ModVersionBuild::factory()->for($version, 'modVersion')->create(['link' => 'https://example.com/next.7z']);

        $this->get(route('mod.version.download', [$version->mod_id, $version->mod->slug, $version->version]))
            ->assertRedirect('https://example.com/next.7z');

        expect($next->refresh()->downloads)->toBe(1);
    });

    it('serves a guest the first visible build on the old URL when the default build covers only unreleased SPT', function (): void {
        SptVersion::factory()->unpublished()->create(['version' => '5.0.0']);
        SptVersion::factory()->create(['version' => '4.0.1']);
        $version = ModVersion::factory()->create([
            'mod_id' => Mod::factory()->create(['published_at' => now()->subDay()])->id,
            'spt_version_constraint' => '~5.0.0',
            'link' => 'https://example.com/spt5.7z',
            'published_at' => now()->subDay(),
            'downloads' => 0,
        ]);
        $unreleased = $version->builds()->sole();
        $released = ModVersionBuild::factory()->for($version, 'modVersion')->create([
            'spt_version_constraint' => '~4.0.0',
            'link' => 'https://example.com/spt4.7z',
        ]);
        $url = route('mod.version.download', [$version->mod_id, $version->mod->slug, $version->version]);

        $this->get($url)->assertRedirect('https://example.com/spt4.7z');

        expect($released->refresh()->downloads)->toBe(1)
            ->and($unreleased->refresh()->downloads)->toBe(0);

        $this->actingAs(User::factory()->moderator()->create())->get($url)->assertRedirect('https://example.com/spt5.7z');

        expect($unreleased->refresh()->downloads)->toBe(1)
            ->and($released->refresh()->downloads)->toBe(1);
    });

    it('keeps serving a visible default build on the old URL', function (): void {
        SptVersion::factory()->create(['version' => '4.0.1']);
        SptVersion::factory()->create(['version' => '3.11.4']);
        $version = ModVersion::factory()->create([
            'mod_id' => Mod::factory()->create(['published_at' => now()->subDay()])->id,
            'spt_version_constraint' => '~4.0.0',
            'link' => 'https://example.com/spt4.7z',
            'published_at' => now()->subDay(),
            'downloads' => 0,
        ]);
        ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => '~3.11.0']);

        $this->get(route('mod.version.download', [$version->mod_id, $version->mod->slug, $version->version]))
            ->assertRedirect('https://example.com/spt4.7z');

        expect($version->builds()->first()->downloads)->toBe(1);
    });

    it('returns 404 on the old URL when every build is disabled', function (): void {
        $version = createDownloadableModVersion();
        $version->builds()->sole()->update(['disabled' => true]);

        $this->get(route('mod.version.download', [$version->mod_id, $version->mod->slug, $version->version]))
            ->assertNotFound();
    });

    it('counts the download on the build, the version and the mod', function (): void {
        $version = createDownloadableModVersion();
        $build = ModVersionBuild::factory()->for($version, 'modVersion')->create();

        $this->get(buildDownloadUrl($version, $build))->assertRedirect($build->link);

        expect($build->refresh()->downloads)->toBe(1)
            ->and($version->refresh()->downloads)->toBe(1)
            ->and($version->mod->refresh()->downloads)->toBe(1);
    });

    it('stores the build id and SPT lines on the tracking event', function (): void {
        SptVersion::factory()->create(['version' => '4.1.0']);
        $version = createDownloadableModVersion();
        $build = ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => '~4.1.0']);

        $this->get(buildDownloadUrl($version, $build));

        $event = TrackingEvent::query()
            ->where('event_name', TrackingEventType::MOD_DOWNLOAD->value)
            ->sole();
        expect($event->visitable_type)->toBe(ModVersion::class)
            ->and($event->visitable_id)->toBe($version->id)
            ->and($event->event_data)->toMatchArray(['build_id' => $build->id, 'spt_line' => 4, 'spt_minor_line' => 4001]);
    });

    it('rate limits per mod across builds', function (): void {
        $user = User::factory()->create();
        $version = createDownloadableModVersion();
        $second = ModVersionBuild::factory()->for($version, 'modVersion')->create();
        $urls = [
            route('mod.version.download', [$version->mod_id, $version->mod->slug, $version->version]),
            buildDownloadUrl($version, $second),
        ];

        foreach (range(0, 4) as $attempt) {
            $this->actingAs($user)->get($urls[$attempt % 2])->assertRedirect();
        }

        $this->actingAs($user)->get($urls[1])->assertStatus(429);
        $this->actingAs($user)->get($urls[0])->assertStatus(429);
    });
});

describe('last download record', function (): void {
    it('records the version a signed-in user downloaded', function (): void {
        $user = User::factory()->create();
        $version = createDownloadableModVersion();

        $this->actingAs($user)
            ->get(route('mod.version.download', [$version->mod_id, $version->mod->slug, $version->version]));

        $row = ModUserDownload::query()->sole();
        expect($row->user_id)->toBe($user->id)
            ->and($row->mod_version_id)->toBe($version->id)
            ->and($row->version)->toBe($version->version);
    });

    it('replaces the record when the user downloads another version of the mod', function (): void {
        $user = User::factory()->create();
        $first = createDownloadableModVersion();
        $second = ModVersion::factory()->create([
            'mod_id' => $first->mod_id,
            'version' => '99.0.0',
            'published_at' => now()->subDay(),
        ]);

        $this->actingAs($user)->get(route('mod.version.download', [$first->mod_id, $first->mod->slug, $first->version]));
        $this->actingAs($user)->get(route('mod.version.download', [$second->mod_id, $first->mod->slug, '99.0.0']));

        expect(ModUserDownload::query()->sole()->mod_version_id)->toBe($second->id);
    });

    it('records nothing for a guest', function (): void {
        $version = createDownloadableModVersion();

        $this->get(route('mod.version.download', [$version->mod_id, $version->mod->slug, $version->version]));

        expect(ModUserDownload::query()->count())->toBe(0);
    });

    it('records nothing for a prefetch', function (): void {
        $version = createDownloadableModVersion();

        $this->actingAs(User::factory()->create())->get(
            route('mod.version.download', [$version->mod_id, $version->mod->slug, $version->version]),
            ['Sec-Purpose' => 'prefetch'],
        );

        expect(ModUserDownload::query()->count())->toBe(0);
    });

    it('records nothing once the rate limit is hit', function (): void {
        $user = User::factory()->create();
        $version = createDownloadableModVersion();
        foreach (range(1, 5) as $_) {
            RateLimiter::increment(modDownloadRateKey($user, $version));
        }

        $this->actingAs($user)
            ->get(route('mod.version.download', [$version->mod_id, $version->mod->slug, $version->version]))
            ->assertStatus(429);

        expect(ModUserDownload::query()->count())->toBe(0);
    });
});
