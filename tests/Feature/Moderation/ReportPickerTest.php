<?php

declare(strict_types=1);

use App\Enums\ReportReason;
use App\Enums\ReportStatus;
use App\Models\Addon;
use App\Models\Comment;
use App\Models\Mod;
use App\Models\ModIssue;
use App\Models\ModList;
use App\Models\ModVersion;
use App\Models\Report;
use App\Models\User;
use App\Services\ReportActionService;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;

it('lists only pending reports, related to the target first', function (): void {
    $mod = Mod::factory()->create();
    $related = pendingReportOn($mod, ['created_at' => now()->subDays(3)]);
    $other = pendingReportOn(Mod::factory()->create());
    pendingReportOn(Mod::factory()->create(), ['status' => ReportStatus::RESOLVED]);

    $ids = resolve(ReportActionService::class)->pendingReportsFor($mod)->pluck('id')->all();

    expect($ids)->toBe([$related->id, $other->id]);
});

it("treats reports on a version's mod as related", function (): void {
    $version = ModVersion::factory()->for(Mod::factory())->create();
    $related = pendingReportOn($version->mod, ['created_at' => now()->subDays(3)]);
    $other = pendingReportOn(Mod::factory()->create());

    $ids = resolve(ReportActionService::class)->pendingReportsFor($version)->pluck('id')->all();

    expect($ids)->toBe([$related->id, $other->id]);
});

it('treats reports on content a user owns or wrote as related', function (): void {
    $user = User::factory()->create();
    $unrelated = pendingReportOn(Mod::factory()->create());
    $onComment = pendingReportOn(Comment::factory()->create(['user_id' => $user->id]), ['created_at' => now()->subDays(2)]);
    $onMod = pendingReportOn(Mod::factory()->create(['owner_id' => $user->id]), ['created_at' => now()->subDays(3)]);

    $ids = resolve(ReportActionService::class)->pendingReportsFor($user)->pluck('id')->all();

    expect($ids)->toBe([$onComment->id, $onMod->id, $unrelated->id]);
});

it('builds the picker label', function (): void {
    $this->freezeSecond();
    $reporter = User::factory()->create(['name' => 'kiki']);
    $report = pendingReportOn(Mod::factory()->create(['name' => 'Better Ammo']), [
        'reporter_id' => $reporter->id,
        'reason' => ReportReason::SPAM,
        'created_at' => now()->subDays(2),
    ]);

    expect($report->pickerLabel())->toBe('#'.$report->id.' Mod "Better Ammo": Spam. Reported by kiki, 2 days ago');
});

it('labels reports on deleted content', function (): void {
    $mod = Mod::factory()->create();
    $report = pendingReportOn($mod);
    $mod->delete();

    expect($report->fresh()->pickerLabel())->toContain('Deleted content');
});

it('renders nothing for users who cannot see reports', function (): void {
    $this->actingAs(User::factory()->create());
    expect(mb_trim(Blade::render('<x-moderation.report-picker />')))->toBeEmpty();

    $this->actingAs(User::factory()->moderator()->create());
    expect(Blade::render('<x-moderation.report-picker />'))->toContain('Related report (optional)');
});

it('labels every reportable type', function (Closure $make, string $expected): void {
    $report = pendingReportOn($make());

    expect($report->fresh()->pickerLabel())->toContain($expected);
})->with([
    'addon' => [fn () => Addon::factory()->create(['name' => 'Fancy Addon']), 'Addon "Fancy Addon"'],
    'comment' => [fn () => Comment::factory()->for(User::factory()->create(['name' => 'Commenter']), 'user')->create(), 'Comment by Commenter'],
    'mod' => [fn () => Mod::factory()->create(['name' => 'Fancy Mod']), 'Mod "Fancy Mod"'],
    'issue' => [fn () => ModIssue::factory()->create(['title' => 'Crash on start']), 'Issue "Crash on start"'],
    'mod list' => [fn () => ModList::factory()->create(['title' => 'My List']), 'Mod list "My List"'],
    'user' => [fn () => User::factory()->create(['name' => 'Someone']), 'User Someone'],
]);

function queryCount(Closure $callback, ?string $table = null): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $callback();
    $queries = collect(DB::getQueryLog())
        ->filter(fn (array $query): bool => $table === null || str_contains($query['query'], 'from `'.$table.'`') || str_contains($query['query'], 'from "'.$table.'"'));
    DB::disableQueryLog();

    return $queries->count();
}

it('loads the pending reports once per request', function (): void {
    pendingReportOn(Mod::factory()->create());
    $service = resolve(ReportActionService::class);

    $target = Mod::factory()->create();

    $count = queryCount(function () use ($service, $target): void {
        $service->pendingReportsFor(null);
        resolve(ReportActionService::class)->pendingReportsFor($target);
    }, 'reports');

    expect($count)->toBe(1);
});

it('does not query more as reports grow', function (): void {
    $queriesFor = function (int $reports): int {
        Once::flush();
        Report::query()->delete();

        foreach (range(1, $reports) as $i) {
            pendingReportOn(Comment::factory()->create());
            pendingReportOn(Mod::factory()->create());
        }

        return queryCount(fn () => resolve(ReportActionService::class)->pendingReportsFor(null)->each->pickerLabel());
    };

    expect($queriesFor(5))->toBe($queriesFor(1));
});
