<?php

declare(strict_types=1);

use App\Models\Comment;
use App\Models\Mod;
use Illuminate\Support\Facades\DB;

function runHiddenByDeletionBackfill(): void
{
    (require database_path('migrations/2026_12_04_000005_backfill_comment_hidden_by_deletion.php'))->up();
}

function buildBackfillThread(bool $deleteTop): array
{
    $mod = Mod::factory()->create();
    $make = fn (?Comment $parent = null): Comment => Comment::factory()->create([
        'commentable_id' => $mod->id,
        'commentable_type' => Mod::class,
        'parent_id' => $parent?->id,
    ]);

    $a = $make();
    $b = $make($a);
    $c = $make($b);

    if ($deleteTop) {
        $a->update(['deleted_at' => now()]);
    }

    DB::table('comments')->update(['hidden_by_deletion' => false]);

    return [$a, $b, $c];
}

it('flags existing chains under deleted comments', function (): void {
    [$a, $b, $c] = buildBackfillThread(deleteTop: true);

    runHiddenByDeletionBackfill();

    expect($a->fresh()->hidden_by_deletion)->toBeFalse()
        ->and($b->fresh()->hidden_by_deletion)->toBeTrue()
        ->and($c->fresh()->hidden_by_deletion)->toBeTrue();
});

it('leaves threads without deleted comments unflagged', function (): void {
    buildBackfillThread(deleteTop: false);

    runHiddenByDeletionBackfill();

    expect(Comment::query()->where('hidden_by_deletion', true)->count())->toBe(0);
});

it('clears a stale flag left after a restore', function (): void {
    [, $b] = buildBackfillThread(deleteTop: false);
    DB::table('comments')->where('id', $b->id)->update(['hidden_by_deletion' => true]);

    runHiddenByDeletionBackfill();

    expect($b->fresh()->hidden_by_deletion)->toBeFalse();
});
