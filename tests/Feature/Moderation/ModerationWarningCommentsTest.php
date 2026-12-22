<?php

declare(strict_types=1);

use App\Models\Comment;
use App\Models\Mod;
use App\Models\User;
use App\Models\UserWarning;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function (): void {
    Notification::fake();
    $this->withoutDefer();

    $this->mod = Mod::factory()->create();
    $this->author = User::factory()->create();
    $this->comment = warnableComment($this->mod, $this->author);
});

function warnableComment(Mod $mod, User $author): Comment
{
    return Comment::factory()->create([
        'commentable_type' => Mod::class,
        'commentable_id' => $mod->id,
        'user_id' => $author->id,
    ]);
}

it('warns the author on a staff soft-delete', function (): void {
    Livewire::actingAs(User::factory()->admin()->create())
        ->test('comment-component', ['commentable' => $this->mod])
        ->call('confirmSoftDeleteComment', $this->comment->id)
        ->set('moderationReason', 'Abusive')
        ->set('moderationUserMessage', 'Your comment was removed')
        ->set('moderationWarn', true)
        ->set('moderationWarnUserId', $this->author->id)
        ->call('softDeleteComment')
        ->assertHasNoErrors()
        ->assertSet('moderationWarn', false)
        ->assertSet('moderationWarnUserId', null);

    $warning = UserWarning::query()->where('user_id', $this->author->id)->sole();

    expect($this->comment->fresh()->isDeleted())->toBeTrue()
        ->and($warning->reason)->toBe('Abusive')
        ->and($warning->user_message)->toBe('Your comment was removed');
});

it('warns the author on mark as spam', function (): void {
    Livewire::actingAs(User::factory()->admin()->create())
        ->test('comment-component', ['commentable' => $this->mod])
        ->call('confirmMarkAsSpam', $this->comment->id)
        ->set('moderationReason', 'Spam')
        ->set('moderationUserMessage', 'Your comment was marked as spam')
        ->set('moderationWarn', true)
        ->set('moderationWarnUserId', $this->author->id)
        ->call('markCommentAsSpam')
        ->assertHasNoErrors()
        ->assertSet('moderationWarn', false)
        ->assertSet('moderationWarnUserId', null);

    expect($this->comment->fresh()->isSpam())->toBeTrue()
        ->and(UserWarning::query()->where('user_id', $this->author->id)->count())->toBe(1);
});

it('warns the author on permanent removal', function (): void {
    Livewire::actingAs(User::factory()->admin()->create())
        ->test('comment-component', ['commentable' => $this->mod])
        ->call('confirmHardDeleteComment', $this->comment->id)
        ->set('moderationReason', 'Abusive')
        ->set('moderationUserMessage', 'Your comment was removed')
        ->set('moderationWarn', true)
        ->set('moderationWarnUserId', $this->author->id)
        ->call('hardDeleteComment')
        ->assertHasNoErrors()
        ->assertSet('moderationWarn', false)
        ->assertSet('moderationWarnUserId', null);

    expect(Comment::query()->whereKey($this->comment->id)->exists())->toBeFalse()
        ->and(UserWarning::query()->where('user_id', $this->author->id)->count())->toBe(1);
});

it('hides the checkbox when the moderator may not warn the author', function (): void {
    $admin = User::factory()->admin()->create();
    $comment = warnableComment($this->mod, $admin);

    Livewire::actingAs(User::factory()->moderator()->create())
        ->test('comment-component', ['commentable' => $this->mod])
        ->call('confirmSoftDeleteComment', $comment->id)
        ->assertSet('showSoftDeleteModal', true)
        ->assertDontSee('Warn '.$admin->name);
});

it('keeps the checkbox off the owner modal', function (): void {
    Livewire::actingAs($this->mod->owner)
        ->test('comment-component', ['commentable' => $this->mod])
        ->call('confirmModOwnerSoftDeleteComment', $this->comment->id)
        ->assertSet('showModOwnerSoftDeleteModal', true)
        ->assertDontSee('Warn '.$this->author->name);
});

it('clears a stale warning when opening another staff confirm', function (): void {
    $second = warnableComment($this->mod, User::factory()->create());

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('comment-component', ['commentable' => $this->mod])
        ->set('moderationWarn', true)
        ->set('moderationWarnUserId', $this->author->id)
        ->call('confirmSoftDeleteComment', $second->id)
        ->assertSet('showSoftDeleteModal', true)
        ->assertSet('moderationWarn', false)
        ->assertSet('moderationWarnUserId', null);
});

it('names the author of the comment whose modal is open', function (): void {
    $alice = User::factory()->create();
    $bob = User::factory()->create();
    $commentA = warnableComment($this->mod, $alice);
    $commentB = warnableComment($this->mod, $bob);

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('comment-component', ['commentable' => $this->mod])
        ->call('confirmSoftDeleteComment', $commentA->id)
        ->set('showSoftDeleteModal', false)
        ->call('confirmMarkAsSpam', $commentB->id)
        ->assertSee('Warn '.$bob->name)
        ->assertDontSee('Warn '.$alice->name);
});
