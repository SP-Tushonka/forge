<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Enums\StatsSubject;
use App\Models\Addon;
use App\Models\AddonCountryDailyDownload;
use App\Models\AddonDailyStat;
use App\Models\AddonVersion;
use App\Models\AddonVersionDailyDownload;
use App\Models\Comment;
use App\Models\Mod;
use App\Models\ModDailyStat;
use App\Models\ModVersion;
use App\Models\SptVersion;
use App\Models\User;
use App\Services\StatsService;
use App\Support\DataTransferObjects\StatsRange;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-09-18 12:00:00', 'UTC'));
    $this->user = User::factory()->create();
    $this->addon = Addon::factory()->create(['owner_id' => $this->user->id]);
    $this->service = resolve(StatsService::class);
    $this->range = StatsRange::make(7, 'daily');
    $this->overview = fn (): array => $this->service->overview(StatsSubject::Addon, $this->user, $this->range);
});

it('builds an addon report with releases, versions, countries and engagement', function (): void {
    $version = AddonVersion::factory()->for($this->addon)->create(['version' => '1.2.0', 'published_at' => '2026-09-15 10:00:00']);
    AddonDailyStat::factory()->create(['addon_id' => $this->addon->id, 'date' => '2026-09-17', 'downloads' => 12, 'views' => 30]);
    AddonVersionDailyDownload::factory()->create(['addon_version_id' => $version->id, 'date' => '2026-09-17', 'downloads' => 12]);
    AddonCountryDailyDownload::factory()->create(['addon_id' => $this->addon->id, 'date' => '2026-09-17', 'country_code' => 'DE', 'downloads' => 12]);
    Comment::factory()->create(['commentable_type' => $this->addon->getMorphClass(), 'commentable_id' => $this->addon->id, 'created_at' => '2026-09-16 10:00:00']);

    $report = $this->service->forAddon($this->addon, $this->range);
    $totals = array_column($report['summary'], 'total', 'key');

    expect(array_keys($report))->toBe(['summary', 'traffic', 'versions', 'countries', 'engagement', 'since'])
        ->and($totals)->toMatchArray(['downloads' => 12, 'views' => 30, 'comments' => 1])
        ->and(collect($report['traffic'])->firstWhere('date', '2026-09-15')['release'])->toBe('1.2.0')
        ->and($report['versions']['labels'])->toBe(['v1' => '1.2.0'])
        ->and($report['countries'][0])->toMatchArray(['label' => 'Germany', 'downloads' => 12]);
});

it('sorts a release above its pre-release', function (): void {
    foreach (['1.0.0-beta', '1.0.0'] as $number) {
        $version = AddonVersion::factory()->for($this->addon)->create([
            'version' => $number,
            'version_major' => 1,
            'version_minor' => 0,
            'version_patch' => 0,
            'version_pre_release' => str_contains($number, '-') ? 'beta' : '',
        ]);
        AddonVersionDailyDownload::factory()->create(['addon_version_id' => $version->id, 'date' => '2026-09-17', 'downloads' => 2]);
    }

    expect($this->service->forAddon($this->addon, $this->range)['versions']['labels'])->toBe(['v1' => '1.0.0', 'v2' => '1.0.0-beta']);
});

it('does not serve a mod report for an addon with the same ID', function (): void {
    $mod = Mod::factory()->create(['id' => $this->addon->id + 5000]);
    $addon = Addon::factory()->create(['id' => $mod->id]);
    ModDailyStat::factory()->create(['mod_id' => $mod->id, 'date' => '2026-09-17', 'downloads' => 40]);
    AddonDailyStat::factory()->create(['addon_id' => $addon->id, 'date' => '2026-09-17', 'downloads' => 3]);

    expect($this->service->forMod($mod, $this->range)['summary'][0]['total'])->toBe(40)
        ->and($this->service->forAddon($addon, $this->range)['summary'][0]['total'])->toBe(3);
});

it('builds the overview from owned addons and those the user can view stats on only', function (): void {
    $this->addon->update(['name' => 'Alpha']);
    Addon::factory()->create(['name' => 'Beta'])->addCollaborator($this->user, [CollaboratorPermission::ViewStats]);
    Addon::factory()->create(['name' => 'Gamma'])->addCollaborator($this->user, [CollaboratorPermission::EditDetails]);
    Addon::factory()->create(['name' => 'Delta']);

    $items = ($this->overview)()['items'];

    expect(array_column($items, 'name'))->toBe(['Alpha', 'Beta'])
        ->and($items[0]['url'])->toBe(route('addon.stats', ['addonId' => $this->addon->id, 'slug' => $this->addon->slug]));
});

it('shows a new addon and drops a revoked one while the overview is cached', function (): void {
    $shared = Addon::factory()->create();
    $shared->addCollaborator($this->user, [CollaboratorPermission::ViewStats]);
    expect(($this->overview)()['items'])->toHaveCount(2);

    $shared->memberships()->delete();
    expect(($this->overview)()['items'])->toHaveCount(1);

    Addon::factory()->create(['owner_id' => $this->user->id, 'name' => 'Brand New']);
    expect(array_column(($this->overview)()['items'], 'name'))->toContain('Brand New');
});

it('names the parent mod only when the user may view it', function (): void {
    SptVersion::query()->firstOrCreate(['version' => '1.0.0'], SptVersion::factory()->make(['version' => '1.0.0'])->toArray());
    $visible = Mod::factory()->create(['name' => 'Visible Mod', 'published_at' => now()->subMonth()]);
    ModVersion::factory()->for($visible)->create(['spt_version_constraint' => '1.0.0', 'disabled' => false, 'published_at' => now()->subDay()]);

    $parents = [
        'a visible' => $visible->id,
        'b unpublished' => Mod::factory()->unpublished()->create()->id,
        'c disabled' => Mod::factory()->disabled()->create()->id,
        'd missing' => null,
    ];
    $this->addon->delete();

    foreach ($parents as $name => $modId) {
        Addon::factory()->create(['owner_id' => $this->user->id, 'name' => $name, 'mod_id' => $modId]);
    }

    expect(array_column(($this->overview)()['items'], 'parent', 'name'))->toBe([
        'a visible' => ['name' => 'Visible Mod', 'url' => $visible->detail_url],
        'b unpublished' => null,
        'c disabled' => null,
        'd missing' => null,
    ]);
});

it('stacks the Detached badge with Disabled or Unpublished', function (): void {
    $this->addon->delete();
    Addon::factory()->detached()->disabled()->create(['owner_id' => $this->user->id, 'name' => 'a']);
    Addon::factory()->detached()->unpublished()->create(['owner_id' => $this->user->id, 'name' => 'b']);
    Addon::factory()->create(['owner_id' => $this->user->id, 'name' => 'c', 'published_at' => now()->subDay()]);

    expect(array_column(($this->overview)()['items'], 'badges'))->toBe([['Disabled', 'Detached'], ['Unpublished', 'Detached'], []]);
});
