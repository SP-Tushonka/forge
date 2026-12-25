<?php

declare(strict_types=1);

use App\Enums\StatsSubject;
use App\Models\AddonVersion;
use App\Models\ModVersion;
use App\Models\SiteDailyStat;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportJsModules\SupportJsModules;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

// With this date, 30 days start on November 25.
beforeEach(function (): void {
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-24 12:00:00', 'UTC'));
    $this->staff = User::factory()->admin()->create();

    $this->day = fn (array $figures, int $line = 4001, StatsSubject $kind = StatsSubject::Mod, string $date = '2026-12-20'): SiteDailyStat => SiteDailyStat::factory()
        ->create(['date' => $date, 'spt_line' => $line, 'kind' => $kind, ...$figures]);
    $this->page = fn (array $query = []): Testable => Livewire::withQueryParams($query)
        ->actingAs($this->staff)
        ->test('pages::admin.content-analytics');
});

it('opens for staff only', function (User $user, int $status): void {
    $this->get(route('admin.content-analytics'))->assertRedirect(route('login'));

    $this->actingAs($user)->get(route('admin.content-analytics'))->assertStatus($status);
})->with([
    'member' => [fn (): User => User::factory()->create(), 403],
    'moderator' => [fn (): User => User::factory()->moderator()->create(), 403],
    'senior moderator' => [fn (): User => User::factory()->seniorModerator()->create(), 403],
    'staff' => [fn (): User => User::factory()->admin()->create(), 200],
]);

it('checks access again on later requests', function (): void {
    $page = ($this->page)()->assertOk();

    $this->staff->update(['user_role_id' => null]);
    $this->staff->unsetRelation('role');

    $page->set('content', 'mod')->assertForbidden();
});

it('reads the filters from the URL and ignores bad values', function (array $query, array $filters): void {
    foreach ([0, 3001, 3010, 5000] as $line) {
        ($this->day)(['downloads' => 1], $line);
    }

    $page = ($this->page)($query);

    foreach (array_combine(['content', 'line', 'days', 'grain'], $filters) as $filter => $value) {
        $page->assertSetStrict($filter, $value);
    }
})->with([
    'nothing' => [[], ['all', 'all', '30', 'daily']],
    'good values' => [['content' => 'addon', 'line' => 'legacy', 'days' => '90', 'grain' => 'weekly'], ['addon', 'legacy', '90', 'weekly']],
    'a line that ends in .0' => [['line' => '5.0'], ['all', '5.0', '30', 'daily']],
    'a line that ends in 0' => [['line' => '3.10'], ['all', '3.10', '30', 'daily']],
    'a grouping the range does not have' => [['days' => 'all', 'grain' => 'daily'], ['all', 'all', 'all', 'monthly']],
    'bad values' => [['content' => 'x', 'line' => '9.9', 'days' => '5', 'grain' => 'hourly'], ['all', 'all', '30', 'daily']],
    'arrays' => [['content' => ['mod'], 'line' => ['5.0'], 'days' => ['7'], 'grain' => ['weekly']], ['all', 'all', '30', 'daily']],
]);

it('switches to an allowed grouping when the range changes', function (): void {
    ($this->page)()
        ->assertSetStrict('grain', 'daily')
        ->set('days', '365')
        ->assertSetStrict('grain', 'weekly')
        ->set('days', 'all')
        ->assertSetStrict('grain', 'weekly')
        ->set('days', '7')
        ->assertSetStrict('grain', 'daily')
        ->set('days', 'nonsense')
        ->assertSetStrict('days', '30');
});

it('loads its script, which cancels a filter change once a newer one follows', function (): void {
    $page = ($this->page)();

    $this->get(SupportJsModules::moduleUrl('pages::admin.content-analytics', $page->effects['scriptModule']))->assertOk();
});

it('opens new tables for other filters and keeps them for the same ones', function (string $property, string $value, bool $keeps): void {
    ($this->day)(['downloads' => 1]);
    $page = ($this->page)();
    $tables = fn (): array => array_column($page->snapshot['memo']['children'], 1);
    $before = $tables();

    $page->set($property, $value)->assertSetStrict($property, $value);

    expect($before)->toHaveCount(1)
        ->and($tables())->toHaveCount(1)
        ->and($tables() === $before)->toBe($keeps);
})->with([
    ['content', 'mod', false],
    ['line', '4.1', false],
    ['days', '90', false],
    ['grain', 'weekly', true],
    ['metric', 'views', true],
]);

it('starts All at the first day of what is picked, on the page and in the tables', function (array $query, string $firstDay): void {
    ($this->day)(['new_items' => 1], date: '2020-11-28');
    ($this->day)(['new_items' => 1], 5000, date: '2026-12-10');
    ($this->day)(['new_items' => 1], kind: StatsSubject::Addon, date: '2025-11-03');

    $filters = ($this->page)(['days' => 'all', ...$query])->assertOk()->instance()->filters;
    $tables = Livewire::withoutLazyLoading()
        ->test('admin.content-analytics-tables', ['kind' => $filters->kind, 'line' => $filters->line, 'days' => 'all'])
        ->assertOk()
        ->instance()
        ->filters;

    expect($filters->range->start()->toDateString())->toBe($firstDay)
        ->and($tables->range->start()->toDateString())->toBe($firstDay);
})->with([
    'everything' => [[], '2020-11-28'],
    'addons' => [['content' => 'addon'], '2025-11-03'],
    'SPT 5.0' => [['line' => '5.0'], '2026-12-10'],
    'nothing recorded' => [['content' => 'addon', 'line' => '5.0'], '2026-12-24'],
]);

it('renders every combination of content, line and range', function (bool $filled, string $content, string $days): void {
    if ($filled) {
        $figures = ['new_items' => 1, 'updates' => 2, 'downloads' => 30, 'views' => 40, 'bytes' => 5 * 1024 ** 2, 'files_without_size' => 1];
        $file = ['created_at' => '2026-12-20 10:00:00', 'content_length' => 5 * 1024 ** 2];

        foreach (StatsSubject::cases() as $kind) {
            foreach ([0, 4001, 5000] as $line) {
                ($this->day)($figures, $line, $kind);
                ($this->day)($figures, $line, $kind, '2024-02-29');
            }
        }

        ModVersion::factory()->create(['spt_version_constraint' => '', ...$file]);
        AddonVersion::factory()->create($file);
    }

    foreach (['all', '5.0', 'legacy'] as $line) {
        ($this->page)(['content' => $content, 'line' => $line, 'days' => $days])
            ->assertOk()
            ->assertSetStrict('content', $content)
            ->assertSetStrict('line', $filled ? $line : 'all')
            ->assertSetStrict('days', $days)
            ->{$filled ? 'assertSeeHtml' : 'assertDontSeeHtml'}('<caption>Uploads</caption>');
    }
})->with(['empty table' => false, 'filled table' => true])
    ->with(['all', 'mod', 'addon'])
    ->with(['7', '30', '90', '120', '365', 'all']);

it('says when there is nothing to show', function (): void {
    $page = ($this->page)()->assertSeeInOrder([
        'Uploads', 'Nothing in this period.',
        'By SPT version', 'Nothing in this period.',
        'Total size uploaded (MB)', 'No known file sizes in this period.',
        'Typical file size (MB)', 'No known file sizes in this period.',
    ]);

    foreach (['uploads', 'views'] as $metric) {
        $page->set('metric', $metric)->assertSeeHtmlInOrder(['By SPT version', 'Nothing in this period.', 'Total size uploaded (MB)']);
    }

    $page->set('metric', 'size')->assertSeeHtmlInOrder(['By SPT version', 'No known file sizes in this period.', 'Total size uploaded (MB)']);
});

it('hides the SPT comparison while a version is picked', function (): void {
    ($this->day)(['downloads' => 5]);

    ($this->page)()
        ->assertSee('By SPT version')
        ->set('line', '4.1')
        ->assertDontSee('By SPT version')
        ->set('line', 'all')
        ->assertSee('By SPT version');
});

it('switches the SPT comparison between downloads, uploads, views and size', function (string $metric, string $heading, string $line): void {
    ($this->day)(['downloads' => 1], 5000);
    ($this->day)(['new_items' => 1], 4001);
    ($this->day)(['views' => 1], 4000);
    ($this->day)(['bytes' => 2 * 1024 ** 2], 3011);

    $page = ($this->page)()
        ->set('metric', $metric)
        ->assertSeeHtml(sprintf('<caption>%s</caption>', $heading))
        ->{$metric === 'views' ? 'assertSee' : 'assertDontSee'}('A page view belongs to a mod or addon, not to a version');

    foreach (['SPT 5.0', 'SPT 4.1', 'SPT 4.0', 'SPT 3.11'] as $column) {
        $page->{$column === $line ? 'assertSeeHtml' : 'assertDontSeeHtml'}(sprintf('<th scope="col">%s</th>', $column));
    }
})->with([
    ['downloads', 'Downloads', 'SPT 5.0'],
    ['uploads', 'Uploads', 'SPT 4.1'],
    ['views', 'Views', 'SPT 4.0'],
    ['size', 'Size (MB)', 'SPT 3.11'],
    'an unknown metric' => ['nonsense', 'Downloads', 'SPT 5.0'],
]);

it('labels every bar by its own date on long ranges and by month', function (string $days, string $grain, ?string $firstLabel): void {
    ($this->day)(['updates' => 1]);
    ($this->day)(['updates' => 1], date: '2020-11-28');

    // On Flux's date axis, long ranges can put two bars on one spot and months can get the label of the month before.
    ($this->page)(['days' => $days, 'grain' => $grain])
        ->assertSetStrict('grain', $grain)
        ->{$firstLabel === null ? 'assertDontSeeHtml' : 'assertSeeHtml'}('scale="categorical"')
        ->{$firstLabel === null ? 'assertDontSee' : 'assertSee'}('"axis":"'.$firstLabel);
})->with([
    ['120', 'daily', null],
    ['120', 'weekly', null],
    ['90', 'monthly', 'Sep 2026'],
    ['120', 'monthly', 'Aug 2026'],
    ['365', 'weekly', 'Dec 22, 2025'],
    ['365', 'monthly', 'Dec 2025'],
    ['all', 'monthly', 'Nov 2020'],
]);

it('puts the ticks of the line chart on the first of the month when grouped by month', function (string $days, string $grain, bool $monthTicks): void {
    ($this->day)(['downloads' => 1], date: '2020-11-28');

    ($this->page)(['days' => $days, 'grain' => $grain])
        ->assertSetStrict('grain', $grain)
        ->{$monthTicks ? 'assertSeeHtml' : 'assertDontSeeHtml'}('interval="month"');
})->with([
    ['120', 'weekly', false],
    ['90', 'monthly', true],
    ['120', 'monthly', true],
    ['365', 'monthly', true],
    'Flux already does so for years of months' => ['all', 'monthly', false],
]);

it('names the unit of file sizes and dashes the days without one', function (): void {
    ($this->day)(['bytes' => 3 * 1024 ** 3]);
    ModVersion::factory()->create(['spt_version_constraint' => '', 'created_at' => '2026-12-23 10:00:00', 'content_length' => 5 * 1024 ** 2]);

    ($this->page)(['days' => '7'])
        ->assertSee('Total size uploaded (GB)')
        ->assertSeeHtmlInOrder(['<caption>Typical file size (MB)</caption>', '<td>Dec 22</td>', '<td>—</td>', '<td>Dec 23</td>', '<td>5</td>']);
});

it('says how many files have no known size', function (int $files, ?string $text): void {
    ($this->day)(['updates' => $files, 'files_without_size' => $files]);

    ($this->page)()->{$text === null ? 'assertDontSee' : 'assertSee'}($text ?? 'no known size');
})->with([
    [0, null],
    [1, '1 file in this period has no known size.'],
    [88, '88 files in this period have no known size.'],
    [1200, '1,200 files in this period have no known size.'],
]);

it('says since when addon views are counted', function (): void {
    ($this->day)(['views' => 5], kind: StatsSubject::Addon, date: '2026-12-10');

    ($this->page)()
        ->assertSee('Addon page views are counted since 2026-12-10.')
        ->set('days', '7')
        ->assertDontSee('Addon page views are counted since');
});

it('says on both charts when downloads and views were first recorded', function (string $metric, string $days, ?string $note, int $charts): void {
    ($this->day)(['new_items' => 1, 'downloads' => 1, 'bytes' => 1024 ** 2], date: '2026-12-10');
    ($this->day)(['views' => 1], date: '2026-12-15');

    $html = ($this->page)(['days' => $days])
        ->set('metric', $metric)
        ->{$charts > 0 ? 'assertSee' : 'assertDontSee'}('Downloads are recorded from 2026-12-10 and page views from 2026-12-15.')
        ->{$note === null ? 'assertDontSee' : 'assertSee'}($note ?? 'are recorded from 2026-12-10. Days before that')
        ->assertDontSee('Days before that show as 0')
        ->html();

    expect(mb_substr_count($html, 'Days before that are empty because nothing was collected yet, not because nobody downloaded or visited.'))->toBe($charts);
})->with([
    ['downloads', '30', 'Downloads are recorded from 2026-12-10. Days before that are empty', 2],
    ['views', '30', 'Views are recorded from 2026-12-15. Days before that are empty', 2],
    ['uploads', '30', null, 1],
    ['size', '30', null, 1],
    'recorded all along' => ['downloads', '7', null, 0],
]);

it('has no column for releases', function (): void {
    ($this->day)(['downloads' => 5, 'views' => 5]);

    ($this->page)()->assertSeeHtml('<caption>Downloads &amp; views</caption>')->assertDontSee('Released');
});

it('lists Content Analytics in the menu for staff only', function (User $user, int $links): void {
    $html = $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();

    expect(mb_substr_count($html, sprintf('href="%s"', route('admin.content-analytics'))))->toBe($links);
})->with([
    'staff' => [fn (): User => User::factory()->admin()->create(), 2],
    'senior moderator' => [fn (): User => User::factory()->seniorModerator()->create(), 0],
]);
