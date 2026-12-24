<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Enums\ModIssueStatus;
use App\Enums\ModIssueType;
use App\Enums\StatsSubject;
use App\Models\Addon;
use App\Models\Comment;
use App\Models\Dependency;
use App\Models\Mod;
use App\Models\ModCountryDailyDownload;
use App\Models\ModDailyStat;
use App\Models\ModIssue;
use App\Models\ModSptLineDailyDownload;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\ModVersionDailyDownload;
use App\Models\PublishingBlock;
use App\Models\SptVersion;
use App\Models\User;
use App\Services\StatsService;
use App\Support\DataTransferObjects\StatsRange;
use App\Support\Stats\DownloadStatsCollector;
use App\Support\Stats\StatsState;
use App\Support\Stats\StatsWriter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Tests\Support\StatsFixtures;

beforeEach(function (): void {
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-09-18 12:00:00', 'UTC'));
    $this->mod = Mod::factory()->create();
    $this->service = resolve(StatsService::class);
    $this->day = function (string $date, int $downloads, int $views = 0, ?Mod $mod = null): void {
        ModDailyStat::factory()->create([
            'mod_id' => ($mod ?? $this->mod)->id,
            'date' => $date,
            'downloads' => $downloads,
            'views' => $views,
        ]);
    };
    $this->tile = fn (array $report, string $key): array => collect($report['summary'])->firstWhere('key', $key);
});

it('totals the range including today and compares complete days', function (): void {
    for ($day = 6; $day <= 11; $day++) {
        ($this->day)(sprintf('2026-09-%02d', $day), 10);
    }

    for ($day = 12; $day <= 17; $day++) {
        ($this->day)(sprintf('2026-09-%02d', $day), 20);
    }

    ($this->day)('2026-09-18', 5);

    $tile = ($this->tile)($this->service->forMod($this->mod, StatsRange::make(7, 'daily')), 'downloads');

    expect($tile['total'])->toBe(125)
        ->and($tile['change'])->toBe(['value' => 100.0, 'absolute' => false]);
});

it('shows an absolute change when the previous period is small', function (): void {
    ($this->day)('2026-09-06', 2);
    ($this->day)('2026-09-12', 5);

    $tile = ($this->tile)($this->service->forMod($this->mod, StatsRange::make(7, 'daily')), 'downloads');

    expect($tile['change'])->toBe(['value' => 3, 'absolute' => true]);
});

it('has no change figure when collection started inside the previous period', function (): void {
    ($this->day)('2026-09-09', 2);
    ($this->day)('2026-09-12', 5);

    $tile = ($this->tile)($this->service->forMod($this->mod, StatsRange::make(7, 'daily')), 'downloads');

    expect($tile['change'])->toBeNull();
});

it('leaves days before collection started as gaps, not zeros', function (): void {
    ($this->day)('2026-09-10', 4);

    $traffic = collect($this->service->forMod($this->mod, StatsRange::make(30, 'daily'))['traffic'])->keyBy('date');

    expect($traffic['2026-09-09']['downloads'])->toBeNull()
        ->and($traffic['2026-09-10']['downloads'])->toBe(4)
        ->and($traffic['2026-09-11']['downloads'])->toBe(0)
        ->and($traffic['2026-09-10']['views'])->toBeNull();
});

it('labels releases and marks today as partial', function (): void {
    ModVersion::factory()->for($this->mod)->create(['version' => '1.2.0', 'disabled' => false, 'published_at' => '2026-09-15 10:00:00']);

    $traffic = collect($this->service->forMod($this->mod, StatsRange::make(7, 'daily'))['traffic']);

    expect($traffic->firstWhere('date', '2026-09-15')['release'])->toBe('1.2.0')
        ->and($traffic->last()['partial'])->toBeTrue()
        ->and($traffic->last()['label'])->toBe('Sep 18 (so far)');
});

it('sums days into ISO weeks', function (): void {
    ($this->day)('2026-09-13', 5);
    ($this->day)('2026-09-14', 3);
    ($this->day)('2026-09-16', 4);

    $traffic = collect($this->service->forMod($this->mod, StatsRange::make(30, 'weekly'))['traffic'])->keyBy('date');

    expect($traffic['2026-09-07']['downloads'])->toBe(5)
        ->and($traffic['2026-09-14']['downloads'])->toBe(7);
});

it('charts the five newest versions and folds the rest into older versions', function (): void {
    foreach (['1.0.0', '1.1.0', '1.2.0', '1.3.0', '1.4.0', '2.0.0'] as $number) {
        [$major, $minor, $patch] = array_map(intval(...), explode('.', $number));
        $version = ModVersion::factory()->for($this->mod)->create([
            'version' => $number,
            'version_major' => $major,
            'version_minor' => $minor,
            'version_patch' => $patch,
            'version_labels' => '',
        ]);
        ModVersionDailyDownload::factory()->create(['mod_version_id' => $version->id, 'mod_id' => $this->mod->id, 'date' => '2026-09-17', 'downloads' => 2]);
    }

    $versions = $this->service->forMod($this->mod, StatsRange::make(7, 'daily'))['versions'];

    expect($versions['labels'])->toBe(['v1' => '2.0.0', 'v2' => '1.4.0', 'v3' => '1.3.0', 'v4' => '1.2.0', 'v5' => '1.1.0', 'older' => 'Older versions'])
        ->and(collect($versions['rows'])->firstWhere('date', '2026-09-17'))->toMatchArray(['v1' => 2, 'v5' => 2, 'older' => 2]);
});

it('reports spt_lines newest first with Legacy last', function (): void {
    foreach ([0 => 1, 3 => 2, 5 => 3, 4 => 4] as $line => $downloads) {
        ModSptLineDailyDownload::query()->forceCreate(['mod_id' => $this->mod->id, 'date' => '2026-09-17', 'spt_line' => $line, 'downloads' => $downloads]);
    }

    ModSptLineDailyDownload::query()->forceCreate(['mod_id' => $this->mod->id, 'date' => '2026-06-01', 'spt_line' => 2, 'downloads' => 9]);

    $lines = $this->service->forMod($this->mod, StatsRange::make(7, 'daily'))['spt_lines'];

    expect($lines['labels'])->toBe(['spt5' => 'SPT 5.x', 'spt4' => 'SPT 4.x', 'spt3' => 'SPT 3.x', 'legacy' => 'Legacy'])
        ->and(collect($lines['rows'])->firstWhere('date', '2026-09-17'))
        ->toMatchArray(['spt5' => 3, 'spt4' => 4, 'spt3' => 2, 'legacy' => 1])
        ->and(collect($lines['rows'])->firstWhere('date', '2026-09-16'))
        ->toMatchArray(['spt5' => 0, 'legacy' => 0]);
});

it('keeps a removed build history under its line', function (): void {
    $version = ModVersion::factory()->for($this->mod)->create();
    $version->defaultBuild->sptVersions()->sync([SptVersion::factory()->create(['version' => '4.1.0'])->id]);
    StatsFixtures::download($version, '2026-09-17 10:00:00', 'DE', 3, 4);

    $day = CarbonImmutable::parse('2026-09-17', 'UTC');
    resolve(StatsWriter::class)->writeDownloads(StatsSubject::Mod, $day, (new DownloadStatsCollector)->forDay(StatsSubject::Mod, $day));
    $version->defaultBuild->delete();

    $lines = $this->service->forMod($this->mod, StatsRange::make(7, 'daily'))['spt_lines'];

    expect($lines['labels'])->toBe(['spt4' => 'SPT 4.x'])
        ->and(collect($lines['rows'])->firstWhere('date', '2026-09-17')['spt4'])->toBe(3);
});

it('marks a late build release as "1.0.0 (SPT 3.11.4)"', function (): void {
    $version = ModVersion::factory()->for($this->mod)->create(['version' => '1.0.0', 'published_at' => '2026-09-10 10:00:00']);
    $build = ModVersionBuild::factory()->for($version, 'modVersion')->create([
        'spt_version_constraint' => '~3.11.0',
        'created_at' => '2026-09-15 10:00:00',
    ]);
    $build->sptVersions()->sync([SptVersion::factory()->create(['version' => '3.11.4'])->id]);

    $version->defaultBuild->forceFill(['created_at' => '2026-09-12 10:00:00'])->saveQuietly();

    $traffic = collect($this->service->forMod($this->mod, StatsRange::make(30, 'daily'))['traffic']);

    expect($traffic->firstWhere('date', '2026-09-10')['release'])->toBe('1.0.0')
        ->and($traffic->firstWhere('date', '2026-09-12')['release'])->toBeNull()
        ->and($traffic->firstWhere('date', '2026-09-15')['release'])->toBe('1.0.0 (SPT 3.11.4)');
});

it('leaves held versions and held late builds off the release markers', function (): void {
    $version = ModVersion::factory()->for($this->mod)->create(['version' => '1.0.0', 'published_at' => '2026-09-10 10:00:00']);
    ModVersionBuild::factory()->held()->for($version, 'modVersion')->create(['created_at' => '2026-09-15 10:00:00']);
    ModVersion::factory()->for($this->mod)->create(['version' => '2.0.0', 'published_at' => '2026-09-12 10:00:00'])
        ->builds()->sole()->update(['held_at' => now()]);

    $traffic = collect($this->service->forMod($this->mod, StatsRange::make(30, 'daily'))['traffic']);

    expect($traffic->firstWhere('date', '2026-09-10')['release'])->toBe('1.0.0')
        ->and($traffic->firstWhere('date', '2026-09-12')['release'])->toBeNull()
        ->and($traffic->firstWhere('date', '2026-09-15')['release'])->toBeNull();
});

it('groups small countries into other and never exposes them', function (): void {
    foreach (['DE' => 50, 'FR' => 12, 'IS' => 3, 'XX' => 5] as $code => $downloads) {
        ModCountryDailyDownload::factory()->create(['mod_id' => $this->mod->id, 'date' => '2026-09-17', 'country_code' => $code, 'downloads' => $downloads]);
    }

    $report = $this->service->forMod($this->mod, StatsRange::make(7, 'daily'));

    expect(array_column($report['countries'], 'label'))->toBe(['Germany', 'France', 'Other (1 country)', 'Unknown'])
        ->and(array_column($report['countries'], 'downloads'))->toBe([50, 12, 3, 5])
        ->and(json_encode($report))->not->toContain('Iceland')
        ->and(json_encode($report))->not->toContain('"IS"');
});

it('includes engagement in the summary', function (): void {
    Comment::factory()->create([
        'commentable_type' => $this->mod->getMorphClass(),
        'commentable_id' => $this->mod->id,
        'created_at' => '2026-09-16 10:00:00',
    ]);

    $tile = ($this->tile)($this->service->forMod($this->mod, StatsRange::make(7, 'daily')), 'comments');

    expect($tile['total'])->toBe(1)
        ->and($tile['change'])->toBe(['value' => 1, 'absolute' => true]);
});

it('lists downstream mods with their downloads in the range', function (): void {
    SptVersion::query()->firstOrCreate(['version' => '1.0.0'], SptVersion::factory()->make(['version' => '1.0.0'])->toArray());
    $dependent = Mod::factory()->create(['name' => 'Weapon Pack']);
    $version = ModVersion::factory()->for($dependent)->create(['spt_version_constraint' => '1.0.0', 'disabled' => false, 'published_at' => now()->subDay()]);
    Dependency::factory()->forModVersion($version)->create(['dependent_mod_id' => $this->mod->id]);
    ($this->day)('2026-09-17', 42, 0, $dependent);

    $downstream = $this->service->forMod($this->mod, StatsRange::make(7, 'daily'))['downstream'];

    expect($downstream['count'])->toBe(1)
        ->and($downstream['top'][0])->toMatchArray(['name' => 'Weapon Pack', 'downloads' => 42]);
});

it('serves a fresh report once the stats version changes', function (): void {
    ($this->day)('2026-09-17', 4);
    $range = StatsRange::make(7, 'daily');
    expect(($this->tile)($this->service->forMod($this->mod, $range), 'downloads')['total'])->toBe(4);

    ModDailyStat::query()->update(['downloads' => 9]);
    expect(($this->tile)($this->service->forMod($this->mod, $range), 'downloads')['total'])->toBe(4);

    resolve(StatsState::class)->bumpVersion();
    expect(($this->tile)($this->service->forMod($this->mod, $range), 'downloads')['total'])->toBe(9);
});

it('builds the overview from owned mods and mods the user can view stats on only', function (): void {
    $user = User::factory()->create();
    $owned = Mod::factory()->create(['owner_id' => $user->id, 'name' => 'Alpha']);
    $coAuthored = Mod::factory()->unpublished()->create(['name' => 'Beta']);
    $coAuthored->addCollaborator($user, [CollaboratorPermission::ViewStats]);
    Mod::factory()->create(['name' => 'Gamma'])->addCollaborator($user, array_values(array_filter(
        CollaboratorPermission::cases(),
        fn (CollaboratorPermission $permission): bool => $permission !== CollaboratorPermission::ViewStats,
    )));
    Mod::factory()->create(['name' => 'Delta']);
    ($this->day)('2026-09-17', 4, 10, $owned);
    ($this->day)('2026-09-17', 6, 0, $coAuthored);

    $report = $this->service->overview(StatsSubject::Mod, $user, StatsRange::make(7, 'daily'));

    expect(array_column($report['items'], 'name'))->toBe(['Alpha', 'Beta'])
        ->and(array_column($report['items'], 'badges'))->toBe([[], ['Unpublished']])
        ->and(($this->tile)($report, 'downloads')['total'])->toBe(10)
        ->and($report['items'][0]['url'])->toBe(route('mod.stats', ['modId' => $owned->id, 'slug' => $owned->slug]));
});

it('gives a blocked owner no stats for that kind only', function (): void {
    $user = User::factory()->create();
    Mod::factory()->create(['owner_id' => $user->id]);
    $addon = Addon::factory()->create(['owner_id' => $user->id]);
    PublishingBlock::factory()->for($user)->create();

    expect($this->service->accessibleIds(StatsSubject::Mod, $user))->toBeEmpty()
        ->and($this->service->accessibleIds(StatsSubject::Addon, $user))->toBe([$addon->id]);
});

it('leaves out the issues panel when the tracker is off', function (): void {
    expect($this->service->forMod($this->mod, StatsRange::make(7, 'daily'))['issues'])->toBeNull();
});

it('builds the issues panel when the tracker is on', function (): void {
    $mod = modWithIssues();
    ModIssue::factory()->for($mod)->create(['type' => ModIssueType::Bug, 'status' => ModIssueStatus::New, 'created_at' => '2026-09-16 08:00:00']);
    ModIssue::factory()->for($mod)->status(ModIssueStatus::Completed)->create([
        'created_at' => '2026-09-14 08:00:00',
        'closed_at' => '2026-09-16 08:00:00',
    ]);

    $issues = $this->service->forMod($mod, StatsRange::make(7, 'daily'))['issues'];

    expect($issues['open_now'])->toBe(1)
        ->and($issues['opened']['total'])->toBe(2)
        ->and($issues['closed']['total'])->toBe(1)
        ->and($issues['median_close'])->toBe('2d')
        ->and(collect($issues['series'])->firstWhere('date', '2026-09-16'))->toMatchArray(['opened' => 1, 'closed' => 1])
        ->and($issues['by_type'])->toBe([['label' => 'Bug', 'count' => 1, 'share' => 100.0]])
        ->and($issues['by_status'])->toBe([['label' => 'New', 'count' => 1, 'share' => 100.0]]);
});
