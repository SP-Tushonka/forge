<?php

declare(strict_types=1);

use App\Jobs\NotifyModSubscribers;
use App\Jobs\ResolveAddonVersionsJob;
use App\Jobs\SendDiscordNotifications;
use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\Mod;
use App\Models\ModSubscription;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\Scopes\PublishedScope;
use App\Models\SptVersion;
use App\Models\User;
use App\Models\VerificationResult;
use App\Notifications\ModVersionReleasedNotification;
use App\Services\AddonVersionService;
use App\Services\DependencyService;
use App\Services\SptVersionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->withoutDefer();
    $this->spt = SptVersion::factory()->create(['version' => '4.0.13']);
    $this->mod = Mod::factory()->create(['published_at' => now()->subDay()]);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function publicVersion(Mod $mod, string $number, array $attributes = []): ModVersion
{
    return ModVersion::factory()->recycle($mod)->create([
        'version' => $number,
        'spt_version_constraint' => '~4.0.0',
        'published_at' => now()->subMinute(),
        ...$attributes,
    ]);
}

function holdOnlyBuild(ModVersion $version): ModVersion
{
    $version->builds()->sole()->update(['held_at' => now()]);

    return $version;
}

/**
 * The wire:key of a version's card on the versions tab. The card's title spans two lines, so its text can't be matched.
 */
function versionCard(ModVersion $version): string
{
    return sprintf('wire:key="mod-show-version-%d-%d"', $version->mod_id, $version->id);
}

it('serves only the public build of a version that also has a held one', function (): void {
    $version = publicVersion($this->mod, '1.0.0');
    $held = $version->builds()->sole();
    $live = ModVersionBuild::factory()->for($version, 'modVersion')->create(['link' => 'https://example.com/live.7z']);
    $held->update(['held_at' => now()]);

    VerificationResult::factory()->forBuild($held)->passed()->create(['file_tree' => ['held.dll']]);
    VerificationResult::factory()->forBuild($live)->passed()->create(['file_tree' => ['live.dll']]);

    $route = [$this->mod->id, $this->mod->slug, $version->version];

    $this->get(route('mod.version.download', $route))->assertRedirect('https://example.com/live.7z');
    $this->get(route('mod.version.build.download', [...$route, $held->id]))->assertForbidden();

    $this->getJson(sprintf('/api/v0/mod/%d/versions', $this->mod->id))
        ->assertOk()
        ->assertJsonCount(1, 'data.0.builds')
        ->assertJsonPath('data.0.builds.0.id', $live->id);

    $this->getJson(sprintf('/api/v0/mod/%d/versions/%d/file-tree', $this->mod->id, $version->id))
        ->assertOk()
        ->assertJsonPath('data.files', ['live.dll']);
});

it('hides a version whose builds are all held', function (): void {
    $public = publicVersion($this->mod, '1.0.0');
    $held = holdOnlyBuild(publicVersion($this->mod, '2.0.0'));

    $onlyHeld = Mod::factory()->create(['published_at' => now()->subDay()]);
    holdOnlyBuild(publicVersion($onlyHeld, '1.0.0'));

    $tab = fn () => Livewire::withoutLazyLoading()->test('mod.show.versions-tab', ['modId' => $this->mod->id]);
    $page = route('mod.show', [$onlyHeld->id, $onlyHeld->slug]);

    $tab()->assertSeeHtml(versionCard($public))->assertDontSeeHtml(versionCard($held));
    $this->get($page)->assertForbidden();
    $this->get(route('mod.version.build.download', [$this->mod->id, $this->mod->slug, '2.0.0', $held->builds()->sole()->id]))
        ->assertForbidden();

    $this->actingAs(User::factory()->create());
    $tab()->assertSeeHtml(versionCard($public))->assertDontSeeHtml(versionCard($held));
    $this->get($page)->assertForbidden();

    $this->actingAs($this->mod->owner);
    $tab()->assertSeeHtml(versionCard($public))->assertSeeHtml(versionCard($held));

    $this->actingAs($onlyHeld->owner)->get($page)->assertOk();
});

it('hides versions whose builds are all disabled from signed-in players', function (): void {
    $public = publicVersion($this->mod, '1.0.0');
    $disabled = publicVersion($this->mod, '2.0.0');
    $disabled->builds()->sole()->update(['disabled' => true]);

    $collaborator = User::factory()->create();
    $this->mod->addCollaborator($collaborator);

    $tab = fn (User $user) => Livewire::withoutLazyLoading()
        ->actingAs($user)
        ->test('mod.show.versions-tab', ['modId' => $this->mod->id]);

    $tab(User::factory()->create())->assertSeeHtml(versionCard($public))->assertDontSeeHtml(versionCard($disabled));
    $tab($collaborator)->assertSeeHtml(versionCard($public))->assertSeeHtml(versionCard($disabled));
    $tab(User::factory()->moderator()->create())->assertSeeHtml(versionCard($public))->assertSeeHtml(versionCard($disabled));

    $this->actingAs(User::factory()->create());

    Livewire::test('pages::mod.show', ['modId' => $this->mod->id, 'slug' => $this->mod->slug])
        ->assertViewHas('versionCount', 1);
});

it('lets the team and staff download a held build', function (): void {
    $version = holdOnlyBuild(publicVersion($this->mod, '1.0.0', ['link' => 'https://example.com/held.7z']));
    $build = $version->builds()->sole();
    $collaborator = User::factory()->create();
    $this->mod->addCollaborator($collaborator);

    $route = [$this->mod->id, $this->mod->slug, $version->version];

    foreach ([$this->mod->owner, $collaborator, User::factory()->moderator()->create()] as $user) {
        $this->actingAs($user)
            ->get(route('mod.version.build.download', [...$route, $build->id]))
            ->assertStatus(307)
            ->assertRedirect('https://example.com/held.7z');
        $this->get(route('mod.version.download', $route))->assertRedirect('https://example.com/held.7z');
    }

    $stranger = User::factory()->create();

    expect(Gate::forUser($stranger)->allows('view', $version->fresh()))->toBeFalse()
        ->and(Gate::forUser($stranger)->allows('download', $build->fresh()))->toBeFalse()
        ->and(Gate::forUser(null)->allows('view', $version->fresh()))->toBeFalse()
        ->and(Gate::forUser($collaborator)->allows('view', $version->fresh()))->toBeTrue();
});

it('lets only the team and staff view and download a held addon version', function (): void {
    $addon = Addon::factory()->for($this->mod)->published()->create();
    $version = AddonVersion::factory()->recycle($addon)->held()->create([
        'version' => '1.0.0',
        'link' => 'https://example.com/held-addon.7z',
        'published_at' => now()->subMinute(),
    ]);
    $route = route('addon.version.download', [$addon->id, $addon->slug, '1.0.0']);
    $held = fn (): AddonVersion => AddonVersion::query()->withoutGlobalScope(PublishedScope::class)->findOrFail($version->id);

    $this->get($route)->assertNotFound();

    foreach ([null, User::factory()->create()] as $user) {
        expect(Gate::forUser($user)->allows('view', $held()))->toBeFalse()
            ->and(Gate::forUser($user)->allows('download', $held()))->toBeFalse();
    }

    foreach ([$addon->owner, User::factory()->moderator()->create()] as $user) {
        expect(Gate::forUser($user)->allows('view', $held()))->toBeTrue();
        $this->actingAs($user)->get($route)->assertStatus(307)->assertRedirect('https://example.com/held-addon.7z');
    }
});

it('leaves held versions out of dependency results', function (): void {
    $library = Mod::factory()->create(['published_at' => now()->subDay()]);
    $old = publicVersion($library, '1.0.0');
    $new = publicVersion($library, '1.1.0');
    $dependency = ['dependent_mod_id' => $library->id, 'constraint' => '^1.0.0'];

    $dependent = publicVersion($this->mod, '1.0.0');
    $dependent->dependencies()->create($dependency);
    $addon = Addon::factory()->for($this->mod)->published()->create();
    $addonVersion = AddonVersion::factory()->recycle($addon)->create(['version' => '1.0.0', 'published_at' => now()->subMinute()]);
    $addonVersion->dependencies()->create($dependency);
    AddonVersion::factory()->recycle($addon)->held()->create(['version' => '2.0.0', 'published_at' => now()->subMinute()]);

    holdOnlyBuild($new);

    $service = resolve(DependencyService::class);

    expect($service->dependencyRowsForModVersion($dependent->id)->pluck('latest_version_id')->all())->toBe([$old->id])
        ->and($service->dependencyRowsForModVersion($dependent->id, $this->spt->id)->pluck('latest_version_id')->all())->toBe([$old->id])
        ->and($service->dependencyRowsForAddonVersion($addonVersion->id)->pluck('latest_version_id')->all())->toBe([$old->id])
        ->and(array_column($service->buildDependencyTree($dependent->id, collect(), collect()) ?? [], 'latest_version_id'))->toBe([$old->id])
        ->and($service->resolveModVersionIds($service->parseModVersionPairs($library->id.':1.0.0,'.$library->id.':1.1.0'))->all())->toBe([$old->id])
        ->and($service->resolveAddonVersionIds($service->parseAddonVersionPairs($addon->id.':1.0.0,'.$addon->id.':2.0.0'))->all())->toBe([$addonVersion->id]);
});

it('shows the newest public dependency version and picks up a released one without re-resolving', function (): void {
    $library = Mod::factory()->create(['published_at' => now()->subDay()]);
    $old = publicVersion($library, '1.0.0');
    $new = holdOnlyBuild(publicVersion($library, '1.1.0'));
    $dependency = ['dependent_mod_id' => $library->id, 'constraint' => '^1.0.0'];

    $dependent = publicVersion($this->mod, '1.0.0');
    $dependent->dependencies()->create($dependency);
    $addon = Addon::factory()->for($this->mod)->published()->create();
    $addonVersion = AddonVersion::factory()->recycle($addon)->create(['published_at' => now()->subMinute()]);
    $addonVersion->dependencies()->create($dependency);

    $shown = fn (): array => [
        $dependent->fresh()->latestDependenciesResolved->pluck('id')->all(),
        $addonVersion->fresh()->latestDependenciesResolved->pluck('id')->all(),
    ];

    expect($shown())->toBe([[$old->id], [$old->id]]);

    $new->builds()->sole()->update(['held_at' => null]);

    expect($shown())->toBe([[$new->id], [$new->id]]);
});

it('offers no held dependency version on the API', function (): void {
    $public = Mod::factory()->create(['published_at' => now()->subDay()]);
    $publicDependency = publicVersion($public, '1.0.0');
    // A pinned version keeps its SPT link while held, so only the held check keeps it out here.
    holdOnlyBuild(publicVersion($public, '1.1.0'))
        ->sptVersions()->syncWithoutDetaching([$this->spt->id => ['pinned_to_spt_publish' => true]]);
    $held = Mod::factory()->create(['published_at' => now()->subDay()]);
    holdOnlyBuild(publicVersion($held, '1.0.0'));

    $dependent = publicVersion($this->mod, '1.0.0');
    foreach ([$public, $held] as $library) {
        $dependent->dependencies()->create(['dependent_mod_id' => $library->id, 'constraint' => '^1.0.0']);
    }

    $response = $this->getJson(sprintf('/api/v0/mods/dependencies?mods=%d:1.0.0&spt_version=4.0.13', $this->mod->id))->assertOk();

    $listed = collect($response->json('data')[$this->mod->id.':1.0.0'])
        ->mapWithKeys(fn (array $node): array => [$node['id'] => $node['latest_compatible_version']['id'] ?? null])
        ->all();

    expect($listed)->toEqual([$public->id => $publicDependency->id, $held->id => null]);
});

it('lists no compatible mod versions that only a held addon version covers', function (): void {
    publicVersion($this->mod, '1.0.0');
    publicVersion($this->mod, '2.0.0');
    $addon = Addon::factory()->for($this->mod)->published()->create();
    AddonVersion::factory()->recycle($addon)->create(['mod_version_constraint' => '^1.0.0']);
    AddonVersion::factory()->recycle($addon)->held()->create(['mod_version_constraint' => '^2.0.0']);

    expect($addon->getAllCompatibleModVersions()->pluck('version')->all())->toBe(['1.0.0']);
});

it('does not index an addon whose only version is held, even when its owner saves it', function (): void {
    $addon = Addon::factory()->for($this->mod)->published()->create();
    $this->actingAs($addon->owner);
    AddonVersion::factory()->recycle($addon)->held()->create(['version' => '2.0.0', 'published_at' => now()->subMinute()]);

    expect($addon->fresh()->shouldBeSearchable())->toBeFalse()
        ->and($addon->fresh()->latestVersion)->toBeNull()
        ->and($addon->fresh()->getCommentableVersion())->toBeNull();

    AddonVersion::factory()->recycle($addon)->create(['version' => '1.0.0', 'published_at' => now()->subMinute()]);

    expect($addon->fresh()->shouldBeSearchable())->toBeTrue()
        ->and($addon->fresh()->latestVersion?->version)->toBe('1.0.0')
        ->and($addon->fresh()->getCommentableVersion())->toBe('1.0.0');
});

it('does not announce a held version or build', function (): void {
    Notification::fake();
    Http::fake(['discord.com/*' => Http::response('', 204)]);
    config([
        'discord-alerts.webhook_urls.mods' => 'https://discord.com/api/webhooks/test-mods',
        'queue.default' => 'sync',
    ]);
    $this->mod->update(['discord_notification_sent' => true]);
    $subscriber = User::factory()->create();
    ModSubscription::factory()->for($subscriber)->for($this->mod)->create();

    $announced = publicVersion($this->mod, '1.0.0', ['subscribers_notified_at' => now()]);
    $version = holdOnlyBuild(publicVersion($this->mod, '2.0.0', [
        'subscribers_notified_at' => null,
        'discord_notification_sent' => false,
    ]));
    $lateBuild = ModVersionBuild::factory()->held()->unannounced()->for($announced, 'modVersion')->create();

    $run = function (): void {
        app()->call(new SendDiscordNotifications()->handle(...));
        new NotifyModSubscribers()->handle();
    };

    $run();

    Http::assertNothingSent();
    Notification::assertNothingSent();

    foreach ([$version->builds()->sole(), $lateBuild] as $build) {
        expect($build->fresh())
            ->subscribers_notified_at->toBeNull()
            ->discord_notification_sent->toBeFalse();
    }

    // Written straight to the rows: releasing is the hold service's job.
    DB::table('mod_version_builds')->whereIn('mod_version_id', [$announced->id, $version->id])->update(['held_at' => null]);
    DB::table('mod_versions')->where('id', $version->id)->update(['held_at' => null]);
    resolve(SptVersionService::class)->resolve($version);

    $run();

    Http::assertSentCount(2);
    Notification::assertSentToTimes($subscriber, ModVersionReleasedNotification::class, 2);
});

it("keeps an addon's compatibility when its addon is unpublished", function (): void {
    $version = publicVersion($this->mod, '1.0.0');
    $addon = Addon::factory()->for($this->mod)->unpublished()->create();
    $addonVersion = AddonVersion::factory()->recycle($addon)->create(['mod_version_constraint' => '^1.0.0']);
    $compatible = fn (): array => DB::table('addon_resolved_mod_versions')
        ->where('addon_version_id', $addonVersion->id)
        ->pluck('mod_version_id')
        ->all();

    resolve(AddonVersionService::class)->resolve(
        AddonVersion::query()->withoutGlobalScope(PublishedScope::class)->findOrFail($addonVersion->id)
    );

    expect($compatible())->toBe([$version->id]);

    $later = publicVersion($this->mod, '1.1.0');

    expect($compatible())->toEqualCanonicalizing([$version->id, $later->id]);

    new ResolveAddonVersionsJob()->handle(resolve(AddonVersionService::class));

    expect($compatible())->toEqualCanonicalizing([$version->id, $later->id]);
});

it('keeps a scheduled mod version in the compatibility list and hides it from guests until its date', function (): void {
    $addon = Addon::factory()->for($this->mod)->published()->create();
    $addonVersion = AddonVersion::factory()->recycle($addon)->create(['mod_version_constraint' => '^1.0.0']);
    $scheduled = publicVersion($this->mod, '1.0.0', ['published_at' => now()->addWeek()]);

    expect(DB::table('addon_resolved_mod_versions')->where('addon_version_id', $addonVersion->id)->pluck('mod_version_id')->all())
        ->toBe([$scheduled->id])
        ->and($addonVersion->compatibleModVersions()->count())->toBe(0);

    $this->travelTo(now()->addWeeks(2));

    expect($addonVersion->compatibleModVersions()->count())->toBe(1);
});

it('lists an addon whose only version is held to its own team and nobody else until release', function (): void {
    publicVersion($this->mod, '1.0.0');
    $owner = User::factory()->create();
    $addon = Addon::factory()->for($this->mod)->for($owner, 'owner')->published()->create(['name' => 'Held Addon']);
    $held = AddonVersion::factory()->recycle($addon)->held()->create(['published_at' => now()->subMinute()]);

    $listed = function (?User $viewer, bool $expected) use ($owner): void {
        $viewer instanceof User ? $this->actingAs($viewer) : auth()->logout();
        $total = $expected ? 1 : 0;

        $tab = Livewire::withoutLazyLoading()->test('mod.show.addons-tab', ['modId' => $this->mod->id])->instance();

        expect($tab->addons->total())->toBe($total)
            ->and($tab->addonCount)->toBe($total)
            ->and($owner->visibleAddonsFor($viewer)->count('addons.id'))->toBe($total);

        Livewire::test('pages::mod.show', ['modId' => $this->mod->id, 'slug' => $this->mod->slug])
            ->assertViewHas('addonCount', $total);
    };

    $stranger = User::factory()->create();

    $listed(null, false);
    $listed($stranger, false);
    $listed($owner, true);

    // Written straight to the row: releasing is the hold service's job.
    DB::table('addon_versions')->where('id', $held->id)->update(['held_at' => null]);

    $listed(null, true);
    $listed($stranger, true);
    $listed($owner, true);
});
