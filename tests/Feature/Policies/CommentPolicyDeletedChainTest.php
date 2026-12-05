<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Models\Addon;
use App\Models\Comment;
use App\Models\Mod;
use App\Models\ModIssue;
use App\Models\ModList;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;

function chainComment(Mod $mod, ?Comment $parent = null, ?User $writer = null): Comment
{
    return Comment::factory()->create([
        'commentable_id' => $mod->id,
        'commentable_type' => Mod::class,
        'parent_id' => $parent?->id,
        'user_id' => $writer?->id ?? User::factory(),
    ]);
}

beforeEach(function (): void {
    Queue::fake();

    $this->mod = Mod::factory()->create();
    $this->roles = collaboratorRoles($this->mod, CollaboratorPermission::ModerateComments);
    $this->writer = User::factory()->create();

    // A is the top comment, B a reply to A that gets deleted, C a reply to B that the deletion hides.
    $this->a = chainComment($this->mod);
    $this->b = chainComment($this->mod, $this->a);
    $this->c = chainComment($this->mod, $this->b, $this->writer);
    $this->b->update(['deleted_at' => now()]);
    $this->c = $this->c->fresh();

    $this->moderatorsOnly = [
        'owner' => true, 'holder' => true, 'member' => false, 'invitee' => false,
        'stranger' => false, 'moderator' => true, 'admin' => true,
    ];
});

it("lets only the moderators of a mod's threads see deleted comments", function (): void {
    expect(rolesAllowed($this->roles, 'viewDeleted', [Comment::class, $this->mod]))->toBe($this->moderatorsOnly)
        ->and(Gate::forUser(null)->allows('viewDeleted', [Comment::class, $this->mod]))->toBeFalse();
});

it('does the same for an addon', function (): void {
    $addon = Addon::factory()->create();

    expect(rolesAllowed(collaboratorRoles($addon, CollaboratorPermission::ModerateComments), 'viewDeleted', [Comment::class, $addon]))
        ->toBe($this->moderatorsOnly);
});

it('does the same for an issue with Moderate issue threads', function (): void {
    $issue = ModIssue::factory()->create();

    expect(rolesAllowed(collaboratorRoles($issue->mod, CollaboratorPermission::ModerateIssueThreads), 'viewDeleted', [Comment::class, $issue]))
        ->toBe($this->moderatorsOnly);
});

it("lets a profile's owner and a list's owner see deleted comments there", function (): void {
    $profile = User::factory()->create();
    $list = ModList::factory()->create();
    $other = User::factory()->create();

    expect(Gate::forUser($profile)->allows('viewDeleted', [Comment::class, $profile]))->toBeTrue()
        ->and(Gate::forUser($other)->allows('viewDeleted', [Comment::class, $profile]))->toBeFalse()
        ->and(Gate::forUser($list->owner)->allows('viewDeleted', [Comment::class, $list]))->toBeTrue()
        ->and(Gate::forUser($other)->allows('viewDeleted', [Comment::class, $list]))->toBeFalse();
});

it('hides a hidden comment from the public', function (): void {
    expect(Gate::forUser(null)->allows('view', $this->c))->toBeFalse()
        ->and(Gate::forUser($this->roles['stranger'])->allows('view', $this->c))->toBeFalse()
        ->and(Gate::forUser($this->writer)->allows('view', $this->c))->toBeFalse()
        ->and(Gate::forUser($this->roles['holder'])->allows('view', $this->c))->toBeTrue()
        ->and(Gate::forUser($this->roles['moderator'])->allows('view', $this->c))->toBeTrue();
});

it('keeps hidden comments from box-less collaborators when comments are disabled', function (): void {
    $this->mod->update(['comments_disabled' => true]);
    $c = $this->c->fresh();

    expect(Gate::forUser($this->roles['member'])->allows('view', $c))->toBeFalse()
        ->and(Gate::forUser($this->roles['holder'])->allows('view', $c))->toBeTrue();
});

it('refuses replies under a hidden comment to the public', function (): void {
    foreach ([$this->c, $this->b] as $parent) {
        expect(Gate::forUser($this->roles['stranger'])->allows('create', [Comment::class, $this->mod, $parent]))->toBeFalse()
            ->and(Gate::forUser($this->roles['holder'])->allows('create', [Comment::class, $this->mod, $parent]))->toBeTrue();
    }
});

it('refuses edits, reactions and reports on a hidden comment to the public', function (): void {
    expect(Gate::forUser($this->writer)->allows('update', $this->c))->toBeFalse()
        ->and(Gate::forUser($this->roles['stranger'])->allows('react', $this->c))->toBeFalse()
        ->and(Gate::forUser($this->roles['stranger'])->allows('report', $this->c))->toBeFalse()
        ->and(Gate::forUser($this->roles['holder'])->allows('react', $this->c))->toBeTrue();
});

it('leaves ordinary comments alone', function (): void {
    $stranger = Gate::forUser($this->roles['stranger']);

    expect($stranger->allows('view', $this->a))->toBeTrue()
        ->and($stranger->allows('react', $this->a))->toBeTrue()
        ->and($stranger->allows('report', $this->a))->toBeTrue();
});

it("keeps the team's soft delete as it was", function (): void {
    $s = chainComment($this->mod, $this->a);

    expect(rolesAllowed($this->roles, 'modOwnerSoftDelete', $s))->toBe([
        'owner' => true, 'holder' => true, 'member' => false, 'invitee' => false,
        'stranger' => false, 'moderator' => false, 'admin' => false,
    ]);
});

it('filters deleted chains in the visibility scope', function (): void {
    $visible = fn (User $user, bool $seesDeleted = false): array => Comment::query()
        ->visibleToUser($user, $seesDeleted)
        ->pluck('id')
        ->all();

    expect($visible($this->roles['stranger']))->toContain($this->a->id)
        ->not->toContain($this->b->id)
        ->not->toContain($this->c->id)
        ->and($visible($this->roles['stranger'], true))->toContain($this->a->id, $this->b->id, $this->c->id)
        ->and($visible($this->roles['moderator']))->toContain($this->a->id, $this->b->id, $this->c->id);
});

it('loads replies per viewer', function (): void {
    $forStranger = $this->mod->loadDescendants($this->a, $this->roles['stranger'])->pluck('id')->all();
    $forHolder = $this->mod->loadDescendants($this->a, $this->roles['holder'])->pluck('id')->all();

    expect($forStranger)->not->toContain($this->b->id)
        ->not->toContain($this->c->id)
        ->and($forHolder)->toContain($this->b->id, $this->c->id);
});
