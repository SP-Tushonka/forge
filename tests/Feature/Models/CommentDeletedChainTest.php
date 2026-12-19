<?php

declare(strict_types=1);

use App\Models\Comment;
use App\Models\Mod;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

function threadComment(Mod $mod, ?Comment $parent = null): Comment
{
    return Comment::factory()->create([
        'commentable_id' => $mod->id,
        'commentable_type' => Mod::class,
        'parent_id' => $parent?->id,
    ]);
}

beforeEach(function (): void {
    $mod = Mod::factory()->create();
    $this->mod = $mod;

    $this->a = threadComment($mod);
    $this->b = threadComment($mod, $this->a);
    $this->c = threadComment($mod, $this->b);
    $this->s = threadComment($mod, $this->a);
});

function flagged(Comment ...$comments): array
{
    return array_map(fn (Comment $comment): bool => $comment->fresh()->hidden_by_deletion, $comments);
}

it('flags every level of the chain below a deleted comment', function (): void {
    $this->a->update(['deleted_at' => now()]);

    expect(flagged($this->a, $this->b, $this->c, $this->s))->toBe([false, true, true, true])
        ->and($this->b->fresh()->deleted_at)->toBeNull()
        ->and($this->c->fresh()->deleted_at)->toBeNull()
        ->and($this->s->fresh()->deleted_at)->toBeNull();
});

it('leaves siblings of a deleted reply alone', function (): void {
    $this->b->update(['deleted_at' => now()]);

    expect(flagged($this->a, $this->b, $this->c, $this->s))->toBe([false, false, true, false]);
});

it('clears the flags when the comment is restored', function (): void {
    $this->a->update(['deleted_at' => now()]);
    $this->a->update(['deleted_at' => null]);

    expect(flagged($this->a, $this->b, $this->c, $this->s))->toBe([false, false, false, false]);
});

it("keeps a separately deleted reply's chain hidden when its ancestor is restored", function (): void {
    $this->b->update(['deleted_at' => now()]);
    $this->a->update(['deleted_at' => now()]);
    $this->a->update(['deleted_at' => null]);

    expect(flagged($this->c, $this->b, $this->s))->toBe([true, false, false])
        ->and($this->b->fresh()->deleted_at)->not->toBeNull();

    $this->b->update(['deleted_at' => null]);

    expect($this->c->fresh()->hidden_by_deletion)->toBeFalse();
});

it('hides a reply posted under a deleted comment from the start', function (): void {
    $this->b->update(['deleted_at' => now()]);

    $d = threadComment($this->mod, $this->c);
    $e = threadComment($this->mod, $this->b);

    expect($d->fresh()->hidden_by_deletion)->toBeTrue()
        ->and($e->fresh()->hidden_by_deletion)->toBeTrue();
});

it('treats a reply that lost its parent as a reply to the top comment', function (): void {
    DB::table('comments')->where('id', $this->c->id)->update(['parent_id' => null]);

    $this->a->update(['deleted_at' => now()]);

    expect($this->c->fresh()->hidden_by_deletion)->toBeTrue();
});

it("lists a reply's chain without its siblings", function (): void {
    expect($this->b->chainIds())->toBe([$this->c->id])
        ->and($this->a->chainIds())->toContain($this->b->id, $this->c->id, $this->s->id)
        ->and($this->a->chainIds())->not->toContain($this->a->id);
});

it("walks an orphan's own chain", function (): void {
    $d = threadComment($this->mod, $this->c);
    DB::table('comments')->where('id', $this->c->id)->update(['parent_id' => null]);

    expect($this->c->fresh()->chainIds())->toBe([$d->id]);
});

it('roots a reply to an orphan in the real thread', function (): void {
    DB::table('comments')->where('id', $this->c->id)->update(['parent_id' => null]);

    $d = threadComment($this->mod, $this->c);

    expect($d->fresh()->root_id)->toBe($this->a->id);
});

it('flushes the homepage comment feed when a mod comment is deleted or restored', function (): void {
    Cache::put('homepage:sections:comments', 'x');
    $this->a->update(['deleted_at' => now()]);

    expect(Cache::has('homepage:sections:comments'))->toBeFalse();

    Cache::put('homepage:sections:comments', 'x');
    $this->a->update(['deleted_at' => null]);

    expect(Cache::has('homepage:sections:comments'))->toBeFalse();
});
