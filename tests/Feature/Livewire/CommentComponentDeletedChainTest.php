<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Models\Comment;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\SptVersion;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function (): void {
    Queue::fake();
    $this->withoutDefer();

    SptVersion::query()->firstOrCreate(['version' => '1.0.0'], SptVersion::factory()->make(['version' => '1.0.0'])->toArray());
    $this->mod = Mod::factory()->create(['published_at' => now()->subHour()]);
    ModVersion::factory()->recycle($this->mod)->create(['spt_version_constraint' => '1.0.0']);

    $this->holder = User::factory()->create();
    $this->mod->addCollaborator($this->holder, [CollaboratorPermission::ModerateComments]);
    $this->stranger = User::factory()->create();
    $this->bWriter = User::factory()->create();

    $comment = fn (string $body, ?Comment $parent = null, array $attributes = []): Comment => Comment::factory()->create([
        'commentable_type' => Mod::class,
        'commentable_id' => $this->mod->id,
        'parent_id' => $parent?->id,
        'body' => $body,
        ...$attributes,
    ]);

    // A is the top comment, B a reply to A, C a reply to B and S a sibling of B.
    $this->a = $comment('Top text');
    $this->b = $comment('Middle text', $this->a, ['user_id' => $this->bWriter->id, 'created_at' => now()->subMinutes(10)]);
    $this->c = $comment('Bottom text', $this->b);
    $this->s = $comment('Sibling text', $this->a);
});

it('hides a deleted reply and its chain but not its siblings', function (): void {
    $this->b->update(['deleted_at' => now()]);

    Livewire::test('comment-component', ['commentable' => $this->mod])
        ->assertSee('Top text')
        ->assertSee('Sibling text')
        ->assertDontSee('Middle text')
        ->assertDontSee('Bottom text')
        ->assertDontSee('[deleted at');

    Livewire::actingAs($this->stranger)
        ->test('comment-component', ['commentable' => $this->mod])
        ->assertSee('Top text')
        ->assertSee('Sibling text')
        ->assertDontSee('Middle text')
        ->assertDontSee('Bottom text')
        ->assertDontSee('[deleted at');
});

it("hides a deleted top comment's whole thread", function (): void {
    $this->a->update(['deleted_at' => now()]);

    $component = Livewire::actingAs($this->stranger)
        ->test('comment-component', ['commentable' => $this->mod])
        ->assertDontSee('Top text')
        ->assertDontSee('Middle text')
        ->assertDontSee('Bottom text')
        ->assertDontSee('Sibling text');

    expect($component->get('commentCount'))->toBe(0);
});

it("shows the thread's moderators what they saw before", function (): void {
    $this->b->update(['deleted_at' => now()]);

    Livewire::actingAs($this->holder)
        ->test('comment-component', ['commentable' => $this->mod])
        ->assertSee('[deleted at')
        ->assertSee('Bottom text')
        ->assertSee('Sibling text')
        ->assertDontSee('Middle text');

    Livewire::actingAs(User::factory()->moderator()->create())
        ->test('comment-component', ['commentable' => $this->mod])
        ->assertSee('Middle text')
        ->assertSee('Comment was deleted on');
});

it("hides the chain from the deleted comment's own writer", function (): void {
    $this->b->update(['deleted_at' => now()]);

    Livewire::actingAs($this->bWriter)
        ->test('comment-component', ['commentable' => $this->mod])
        ->assertDontSee('[deleted at')
        ->assertDontSee('Bottom text');
});

it('brings the chain back when the comment is restored', function (): void {
    $this->b->update(['deleted_at' => now()]);
    $this->b->update(['deleted_at' => null]);

    Livewire::actingAs($this->stranger)
        ->test('comment-component', ['commentable' => $this->mod])
        ->assertSee('Middle text')
        ->assertSee('Bottom text');
});

it('counts only what the viewer can see', function (): void {
    $this->b->update(['deleted_at' => now()]);

    foreach ([[$this->stranger, 2, 1], [$this->holder, 4, 3]] as [$viewer, $count, $replies]) {
        $thread = Livewire::actingAs($viewer)->test('comment-component', ['commentable' => $this->mod]);
        $page = Livewire::actingAs($viewer)
            ->test('pages::mod.show', ['modId' => $this->mod->id, 'slug' => $this->mod->slug]);

        expect($thread->get('commentCount'))->toBe($count)
            ->and($thread->get('descendantCounts'))->toEqual([$this->a->id => $replies])
            ->and($page->instance()->getCommentCount())->toBe($count);
    }
});

it("drops the chain from the author's view right after they delete it", function (): void {
    Livewire::actingAs($this->bWriter)
        ->test('comment-component', ['commentable' => $this->mod])
        ->assertSee('Bottom text')
        ->call('deleteComment', $this->b->id)
        ->assertDontSee('Bottom text');

    expect($this->b->fresh()?->deleted_at)->not->toBeNull();
});

it("soft-deletes an author's quick delete of a reply that has replies", function (): void {
    $this->b->update(['created_at' => now()]);

    Livewire::actingAs($this->bWriter)
        ->test('comment-component', ['commentable' => $this->mod])
        ->call('deleteComment', $this->b->id);

    expect($this->b->fresh()?->deleted_at)->not->toBeNull()
        ->and($this->c->fresh()?->hidden_by_deletion)->toBeTrue();

    Livewire::actingAs($this->stranger)
        ->test('comment-component', ['commentable' => $this->mod])
        ->assertDontSee('Bottom text')
        ->assertDontSee('Middle text');
});

it('ignores a deep link to a hidden comment', function (): void {
    $this->b->update(['deleted_at' => now()]);

    Livewire::actingAs($this->stranger)
        ->test('comment-component', ['commentable' => $this->mod])
        ->call('handleDeepLink', $this->c->id)
        ->assertNotDispatched('scroll-to-comment')
        ->call('handleDeepLink', $this->s->id)
        ->assertDispatched('scroll-to-comment');
});

it("hard-deletes a reply's whole chain and nothing else", function (): void {
    Livewire::actingAs(User::factory()->admin()->create())
        ->test('comment-component', ['commentable' => $this->mod])
        ->call('confirmHardDeleteComment', $this->b->id)
        ->assertSet('hardDeleteDescendantCount', 1)
        ->set('moderationReason', 'Policy violation')
        ->set('moderationUserMessage', 'Please keep comments on topic.')
        ->call('hardDeleteComment')
        ->assertHasNoErrors();

    $this->assertModelMissing($this->b);
    $this->assertModelMissing($this->c);
    $this->assertModelExists($this->a);
    $this->assertModelExists($this->s);
});

it('refuses a version that belongs to another comment', function (): void {
    $this->b->update(['deleted_at' => now()]);
    $own = Comment::factory()->create([
        'commentable_type' => Mod::class,
        'commentable_id' => $this->mod->id,
        'user_id' => $this->stranger->id,
        'body' => 'Own text',
    ]);

    Livewire::actingAs($this->stranger)
        ->test('comment-component', ['commentable' => $this->mod])
        ->assertDontSee('Middle text')
        ->call('openVersionModal', $own->id, $this->b->versions()->value('id'))
        ->assertNotFound();
});
