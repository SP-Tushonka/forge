<?php

declare(strict_types=1);

use App\Enums\StatsSubject;
use App\Models\Addon;
use App\Models\AddonDailyStat;
use App\Models\Mod;
use App\Models\ModCategory;
use App\Models\ModDailyStat;
use App\Models\ModVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function (): void {
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-24 12:00:00', 'UTC'));

    $this->tables = fn (string $days = '30', ?StatsSubject $kind = null, ?int $line = null, ?User $user = null): Testable => Livewire::withoutLazyLoading()
        ->actingAs($user ?? User::factory()->admin()->create())
        ->test('admin.content-analytics-tables', ['kind' => $kind, 'line' => $line, 'days' => $days]);
    $this->mod = fn (string $name, array $attributes = []): Mod => Mod::factory()
        ->create(['name' => $name, 'created_at' => '2024-01-01 10:00:00', ...$attributes]);
    $this->daily = fn (Mod $mod, string $date, int $downloads = 0, int $views = 0): ModDailyStat => ModDailyStat::factory()
        ->create(['mod_id' => $mod->id, 'date' => $date, 'downloads' => $downloads, 'views' => $views]);
});

it('rejects anyone who is not staff', function (User $user): void {
    ($this->tables)(user: $user)->assertForbidden();
})->with([
    'member' => fn (): User => User::factory()->create(),
    'moderator' => fn (): User => User::factory()->moderator()->create(),
    'senior moderator' => fn (): User => User::factory()->seniorModerator()->create(),
]);

it('checks access again on later requests', function (): void {
    $staff = User::factory()->admin()->create();
    $panel = ($this->tables)(user: $staff)->assertOk();

    $staff->update(['user_role_id' => null]);
    $staff->unsetRelation('role');

    $panel->refresh()->assertForbidden();
});

it('does not let the browser change its filters', function (string $filter, int|string $value): void {
    $panel = ($this->tables)()->assertOk();

    expect(fn () => $panel->set($filter, $value))->toThrow(CannotUpdateLockedPropertyException::class);
})->with([
    ['kind', 'mod'],
    ['line', 4001],
    ['days', 'all'],
]);

it('says when a list covers less than the chosen range', function (): void {
    $mod = ($this->mod)('Mod');
    ($this->daily)($mod, '2026-11-14', downloads: 5);
    ($this->daily)($mod, '2026-11-24', views: 5);

    ($this->tables)('90')->assertSeeInOrder([
        'Categories', 'Mods only. Downloads cover the last 41 days, views the last 31 days.',
        'Top countries (downloads)', 'Covers the last 41 days.',
        'Most downloaded', 'Covers the last 41 days.',
        'Most viewed', 'Covers the last 31 days.',
        'Fastest rising', 'Downloads gained over the last 21 days, compared with the same time before.',
    ]);

    ($this->tables)('30')->assertSee('Mods only.')->assertDontSee(['Covers the last', 'Downloads cover the last']);
});

it('explains the categories when only downloads or only views are shorter', function (string $downloadsFrom, string $viewsFrom, string $text): void {
    $mod = ($this->mod)('Mod');
    ($this->daily)($mod, $downloadsFrom, downloads: 5);
    ($this->daily)($mod, $viewsFrom, views: 5);

    ($this->tables)('30')->assertSee($text);
})->with([
    'downloads' => ['2026-12-15', '2026-11-01', 'Downloads cover the last 10 days, views the last 30 days.'],
    'views' => ['2026-11-01', '2026-12-15', 'Downloads cover the last 30 days, views the last 10 days.'],
]);

it('says that countries cover all SPT versions when one is picked', function (?int $line, bool $picked): void {
    ($this->tables)(line: $line)
        ->{$picked ? 'assertSee' : 'assertDontSee'}('Covers all SPT versions.')
        ->{$picked ? 'assertSee' : 'assertDontSee'}('these figures are approximate');
})->with([
    'all versions' => [null, false],
    'SPT 4.1' => [4001, true],
    'Legacy' => [0, true],
]);

it('says when there is nothing to list', function (): void {
    ($this->tables)()->assertSeeInOrder([
        'Categories', 'Nothing in this period.',
        'Top countries (downloads)', 'No downloads in this period.',
        'Most downloaded', 'Nothing in this period.',
        'Most viewed', 'Nothing in this period.',
        'Fastest rising', 'Not enough history to compare yet.',
        'Largest files', 'Nothing in this period.',
    ]);
});

it('has categories for mods only', function (): void {
    $weapons = ModCategory::factory()->create(['title' => 'Weapons']);
    ($this->daily)(($this->mod)('Mod', ['category_id' => $weapons->id]), '2026-12-20', downloads: 5);

    ($this->tables)()->assertSee(['Weapons', 'Mods only.']);
    ($this->tables)(kind: StatsSubject::Mod)->assertSee('Weapons')->assertDontSee('Mods only.');
    ($this->tables)(kind: StatsSubject::Addon)->assertDontSee(['Weapons', 'Categories']);
});

it('links each item to its stats page, with its state and whether it is an addon', function (): void {
    $draft = Mod::factory()->unpublished()->create(['name' => 'Draft mod']);
    $addon = Addon::factory()->for($draft)->create(['name' => 'Some addon']);
    ($this->daily)($draft, '2026-12-20', downloads: 1234);
    AddonDailyStat::factory()->create(['addon_id' => $addon->id, 'date' => '2026-12-20', 'downloads' => 5, 'views' => 0]);

    ($this->tables)()->assertSeeInOrder([
        'Most downloaded',
        route('mod.stats', ['modId' => $draft->id, 'slug' => $draft->slug]), 'Draft mod', 'Unpublished', '1,234',
        route('addon.stats', ['addonId' => $addon->id, 'slug' => $addon->slug]), 'Some addon', 'Addon', '5',
        'Most viewed',
    ]);
});

it('shows the version and size of the largest files', function (): void {
    ModVersion::factory()->for(($this->mod)('Big mod'))->create([
        'version' => '1.2.3',
        'spt_version_constraint' => '',
        'content_length' => 1536 * 1024 ** 2,
        'created_at' => '2026-12-20 10:00:00',
    ]);

    ($this->tables)()->assertSeeInOrder(['Largest files', 'Big mod', '1.2.3', '1.5 GB']);
});
