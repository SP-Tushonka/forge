<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Enums\SpamStatus;
use App\Models\Addon;
use App\Models\Comment;
use App\Models\CommentBan;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\User;
use App\Policies\CommentPolicy;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    // Enable Akismet so the CommentObserver dispatches the queued spam check (which Queue::fake() then swallows)
    // instead of marking the comment clean inline. The factory-seeded spam_status values these policy tests rely on
    // would otherwise be overwritten by the inline path.
    Config::set('akismet.enabled', true);

    Queue::fake(); // Prevent spam check jobs from running

    $this->user = User::factory()->create();
    $this->otherUser = User::factory()->create();

    // Create moderator with proper role
    $this->moderator = User::factory()->moderator()->create();

    // Create admin with proper role
    $this->admin = User::factory()->admin()->create();

    $this->mod = Mod::factory()->create();
    $this->addon = Addon::factory()->create();
    $this->policy = new CommentPolicy;
});

describe('seeRibbon Policy Method', function (): void {
    it('returns false for guests', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create([
            'spam_status' => SpamStatus::PENDING->value,
        ]);

        expect($this->policy->seeRibbon(null, $comment))->toBeFalse();
    });

    it('returns false for regular users', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create([
            'spam_status' => SpamStatus::PENDING->value,
        ]);

        expect($this->policy->seeRibbon($this->user, $comment))->toBeFalse();
    });

    it('returns false for clean comments even for moderators', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create([
            'spam_status' => SpamStatus::CLEAN->value,
        ]);

        expect($this->policy->seeRibbon($this->moderator, $comment))->toBeFalse()
            ->and($this->policy->seeRibbon($this->admin, $comment))->toBeFalse();
    });

    it('returns true for spam comments to moderators', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create([
            'spam_status' => SpamStatus::SPAM->value,
            'user_id' => $this->user->id,
        ]);

        expect($this->policy->seeRibbon($this->moderator, $comment))->toBeTrue();
    });

    it('returns true for spam comments to admins', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create([
            'spam_status' => SpamStatus::SPAM->value,
            'user_id' => $this->user->id,
        ]);

        expect($this->policy->seeRibbon($this->admin, $comment))->toBeTrue();
    });

    it('returns true for pending comments to moderators who are not the author', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create([
            'spam_status' => SpamStatus::PENDING->value,
            'user_id' => $this->user->id,
        ]);

        expect($this->policy->seeRibbon($this->moderator, $comment))->toBeTrue();
    });

    it('returns false for pending comments to moderators who are the author', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create([
            'spam_status' => SpamStatus::PENDING->value,
            'user_id' => $this->moderator->id,
        ]);

        expect($this->policy->seeRibbon($this->moderator, $comment))->toBeFalse();
    });

    it('returns true for pending comments to admins who are not the author', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create([
            'spam_status' => SpamStatus::PENDING->value,
            'user_id' => $this->user->id,
        ]);

        expect($this->policy->seeRibbon($this->admin, $comment))->toBeTrue();
    });

    it('returns false for pending comments to admins who are the author', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create([
            'spam_status' => SpamStatus::PENDING->value,
            'user_id' => $this->admin->id,
        ]);

        expect($this->policy->seeRibbon($this->admin, $comment))->toBeFalse();
    });
});

describe('modOwnerSoftDelete Policy Method', function (): void {
    it('returns false for already deleted comments', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create([
            'deleted_at' => now(),
        ]);

        expect($this->policy->modOwnerSoftDelete($this->user, $comment))->toBeFalse();
    });

    it('returns false for moderators who are not mod owners or authors', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create();

        expect($this->policy->modOwnerSoftDelete($this->moderator, $comment))->toBeFalse();
    });

    it('returns false for admins who are not mod owners or authors', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create();

        expect($this->policy->modOwnerSoftDelete($this->admin, $comment))->toBeFalse();
    });

    it('returns false for regular users who are not mod owners or authors', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create();

        expect($this->policy->modOwnerSoftDelete($this->user, $comment))->toBeFalse();
    });

    it('returns true for mod owners', function (): void {
        $modOwner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $modOwner->id]);
        $comment = Comment::factory()->for($mod, 'commentable')->create();

        expect($this->policy->modOwnerSoftDelete($modOwner, $comment))->toBeTrue();
    });

    it('returns false for users who do not own the profile being commented on', function (): void {
        $profileOwner = User::factory()->create();
        $comment = Comment::factory()->for($profileOwner, 'commentable')->create();

        expect($this->policy->modOwnerSoftDelete($this->user, $comment))->toBeFalse();
    });

    it('returns false for mod owners on different mods', function (): void {
        $modOwner = User::factory()->create();
        $mod1 = Mod::factory()->create(['owner_id' => $modOwner->id]);
        $mod2 = Mod::factory()->create();
        $comment = Comment::factory()->for($mod2, 'commentable')->create();

        expect($this->policy->modOwnerSoftDelete($modOwner, $comment))->toBeFalse();
    });

    it('returns false for mod owners deleting a comment written by a moderator', function (): void {
        $modOwner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $modOwner->id]);
        $comment = Comment::factory()->for($mod, 'commentable')->create([
            'user_id' => $this->moderator->id,
        ]);

        expect($this->policy->modOwnerSoftDelete($modOwner, $comment))->toBeFalse();
    });

    it('returns false for mod owners deleting a comment written by an administrator', function (): void {
        $modOwner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $modOwner->id]);
        $comment = Comment::factory()->for($mod, 'commentable')->create([
            'user_id' => $this->admin->id,
        ]);

        expect($this->policy->modOwnerSoftDelete($modOwner, $comment))->toBeFalse();
    });

    it('returns false for a member with ModerateComments deleting a comment written by a moderator', function (): void {
        $modAuthor = User::factory()->create();
        $mod = Mod::factory()->create();
        $mod->addCollaborator($modAuthor, [CollaboratorPermission::ModerateComments]);

        $comment = Comment::factory()->for($mod, 'commentable')->create([
            'user_id' => $this->moderator->id,
        ]);

        expect($this->policy->modOwnerSoftDelete($modAuthor, $comment))->toBeFalse();
    });

    it('returns true for administrators who are also mod owners', function (): void {
        $mod = Mod::factory()->create(['owner_id' => $this->admin->id]);
        $comment = Comment::factory()->for($mod, 'commentable')->create();

        expect($this->policy->modOwnerSoftDelete($this->admin, $comment))->toBeTrue();
    });

    it('returns true for moderators who are also members with ModerateComments', function (): void {
        $mod = Mod::factory()->create();
        $mod->addCollaborator($this->moderator, [CollaboratorPermission::ModerateComments]);

        $comment = Comment::factory()->for($mod, 'commentable')->create();

        expect($this->policy->modOwnerSoftDelete($this->moderator, $comment))->toBeTrue();
    });

    it('returns true for user profile owners on their own profile comments', function (): void {
        $profileOwner = User::factory()->create();
        $commenter = User::factory()->create();

        $comment = Comment::factory()->create([
            'commentable_type' => User::class,
            'commentable_id' => $profileOwner->id,
            'user_id' => $commenter->id,
        ]);

        expect($this->policy->modOwnerSoftDelete($profileOwner, $comment))->toBeTrue();
    });

    it('returns false for users on other users profile comments', function (): void {
        $profileOwner = User::factory()->create();
        $otherUser = User::factory()->create();
        $commenter = User::factory()->create();

        $comment = Comment::factory()->create([
            'commentable_type' => User::class,
            'commentable_id' => $profileOwner->id,
            'user_id' => $commenter->id,
        ]);

        expect($this->policy->modOwnerSoftDelete($otherUser, $comment))->toBeFalse();
    });

    it('returns true for administrators who own profile being commented on', function (): void {
        $comment = Comment::factory()->create([
            'commentable_type' => User::class,
            'commentable_id' => $this->admin->id,
            'user_id' => $this->user->id,
        ]);

        expect($this->policy->modOwnerSoftDelete($this->admin, $comment))->toBeTrue();
    });

    it('returns false for mod owners trying to delete comments made by administrators', function (): void {
        $modOwner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $modOwner->id]);
        $comment = Comment::factory()->for($mod, 'commentable')->create([
            'user_id' => $this->admin->id,
        ]);

        expect($this->policy->modOwnerSoftDelete($modOwner, $comment))->toBeFalse();
    });

    it('returns false for mod owners trying to delete comments made by moderators', function (): void {
        $modOwner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $modOwner->id]);
        $comment = Comment::factory()->for($mod, 'commentable')->create([
            'user_id' => $this->moderator->id,
        ]);

        expect($this->policy->modOwnerSoftDelete($modOwner, $comment))->toBeFalse();
    });

    it('returns false for profile owners trying to delete comments made by administrators', function (): void {
        $profileOwner = User::factory()->create();
        $comment = Comment::factory()->create([
            'commentable_type' => User::class,
            'commentable_id' => $profileOwner->id,
            'user_id' => $this->admin->id,
        ]);

        expect($this->policy->modOwnerSoftDelete($profileOwner, $comment))->toBeFalse();
    });

    it('returns false for profile owners trying to delete comments made by moderators', function (): void {
        $profileOwner = User::factory()->create();
        $comment = Comment::factory()->create([
            'commentable_type' => User::class,
            'commentable_id' => $profileOwner->id,
            'user_id' => $this->moderator->id,
        ]);

        expect($this->policy->modOwnerSoftDelete($profileOwner, $comment))->toBeFalse();
    });
});

describe('modOwnerRestore Policy Method', function (): void {
    it('returns false for non-deleted comments', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create();

        expect($this->policy->modOwnerRestore($this->user, $comment))->toBeFalse();
    });

    it('returns true for mod owners on mod comments they deleted themselves', function (): void {
        $modOwner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $modOwner->id]);
        $comment = Comment::factory()->for($mod, 'commentable')->create([
            'deleted_at' => now(),
            'deleted_by' => $modOwner->id,
        ]);

        expect($this->policy->modOwnerRestore($modOwner, $comment))->toBeTrue();
    });

    it('returns true for profile owners on profile comments they deleted themselves', function (): void {
        $profileOwner = User::factory()->create();
        $comment = Comment::factory()->create([
            'commentable_type' => User::class,
            'commentable_id' => $profileOwner->id,
            'user_id' => $this->user->id,
            'deleted_at' => now(),
            'deleted_by' => $profileOwner->id,
        ]);

        expect($this->policy->modOwnerRestore($profileOwner, $comment))->toBeTrue();
    });

    it('returns false for users who do not own the mod or profile', function (): void {
        $profileOwner = User::factory()->create();
        $comment = Comment::factory()->create([
            'commentable_type' => User::class,
            'commentable_id' => $profileOwner->id,
            'user_id' => $this->user->id,
            'deleted_at' => now(),
            'deleted_by' => $this->user->id,
        ]);

        expect($this->policy->modOwnerRestore($this->user, $comment))->toBeFalse();
    });

    it('returns true for administrators who own the profile being commented on', function (): void {
        $comment = Comment::factory()->create([
            'commentable_type' => User::class,
            'commentable_id' => $this->admin->id,
            'user_id' => $this->user->id,
            'deleted_at' => now(),
            'deleted_by' => $this->user->id,
        ]);

        expect($this->policy->modOwnerRestore($this->admin, $comment))->toBeTrue();
    });

    it('returns true for moderators who are members with ModerateComments regardless of who deleted the comment', function (): void {
        $mod = Mod::factory()->create();
        $mod->addCollaborator($this->moderator, [CollaboratorPermission::ModerateComments]);

        $comment = Comment::factory()->for($mod, 'commentable')->create([
            'deleted_at' => now(),
            'deleted_by' => $this->user->id,
        ]);

        expect($this->policy->modOwnerRestore($this->moderator, $comment))->toBeTrue();
    });

    it('returns true for moderators who are members with ModerateComments when the deletion predates deleted_by', function (): void {
        $mod = Mod::factory()->create();
        $mod->addCollaborator($this->moderator, [CollaboratorPermission::ModerateComments]);

        $comment = Comment::factory()->for($mod, 'commentable')->create([
            'deleted_at' => now(),
            'deleted_by' => null,
        ]);

        expect($this->policy->modOwnerRestore($this->moderator, $comment))->toBeTrue();
    });

    it('returns false for mod owners trying to undo a moderator deletion', function (): void {
        $modOwner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $modOwner->id]);
        $comment = Comment::factory()->for($mod, 'commentable')->create([
            'deleted_at' => now(),
            'deleted_by' => $this->moderator->id,
        ]);

        expect($this->policy->modOwnerRestore($modOwner, $comment))->toBeFalse();
    });

    it('returns false for mod owners trying to undo the comment author deleting their own comment', function (): void {
        $modOwner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $modOwner->id]);
        $comment = Comment::factory()->for($mod, 'commentable')->create([
            'user_id' => $this->user->id,
            'deleted_at' => now(),
            'deleted_by' => $this->user->id,
        ]);

        expect($this->policy->modOwnerRestore($modOwner, $comment))->toBeFalse();
    });

    it('returns false when the deletion predates deleted_by', function (): void {
        $modOwner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $modOwner->id]);
        $comment = Comment::factory()->for($mod, 'commentable')->create([
            'deleted_at' => now(),
            'deleted_by' => null,
        ]);

        expect($this->policy->modOwnerRestore($modOwner, $comment))->toBeFalse();
    });

    it('returns false for mod owners trying to restore deleted comments made by administrators', function (): void {
        $modOwner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $modOwner->id]);
        $comment = Comment::factory()->for($mod, 'commentable')->create([
            'user_id' => $this->admin->id,
            'deleted_at' => now(),
        ]);

        expect($this->policy->modOwnerRestore($modOwner, $comment))->toBeFalse();
    });

    it('returns false for mod owners trying to restore deleted comments made by moderators', function (): void {
        $modOwner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $modOwner->id]);
        $comment = Comment::factory()->for($mod, 'commentable')->create([
            'user_id' => $this->moderator->id,
            'deleted_at' => now(),
        ]);

        expect($this->policy->modOwnerRestore($modOwner, $comment))->toBeFalse();
    });

    it('returns false for profile owners trying to restore deleted comments made by administrators', function (): void {
        $profileOwner = User::factory()->create();
        $comment = Comment::factory()->create([
            'commentable_type' => User::class,
            'commentable_id' => $profileOwner->id,
            'user_id' => $this->admin->id,
            'deleted_at' => now(),
        ]);

        expect($this->policy->modOwnerRestore($profileOwner, $comment))->toBeFalse();
    });

    it('returns false for profile owners trying to restore deleted comments made by moderators', function (): void {
        $profileOwner = User::factory()->create();
        $comment = Comment::factory()->create([
            'commentable_type' => User::class,
            'commentable_id' => $profileOwner->id,
            'user_id' => $this->moderator->id,
            'deleted_at' => now(),
        ]);

        expect($this->policy->modOwnerRestore($profileOwner, $comment))->toBeFalse();
    });
});

describe('editing moderated comments', function (): void {
    it('stops an author editing their own comment once it is deleted', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create([
            'user_id' => $this->user->id,
            'deleted_at' => now(),
            'deleted_by' => $this->moderator->id,
        ]);

        expect($this->policy->update($this->user, $comment))->toBeFalse();
    });

    it('stops an author editing their own comment when it is flagged as spam', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create([
            'user_id' => $this->user->id,
            'spam_status' => SpamStatus::SPAM,
        ]);

        expect($this->policy->update($this->user, $comment))->toBeFalse();
    });

    it('still allows an author to edit a live comment staff have ruled on', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create([
            'user_id' => $this->user->id,
            'staff_moderated_at' => now(),
        ]);

        expect($this->policy->update($this->user, $comment))->toBeTrue();
    });
});

describe('staff ruling lock', function (): void {
    it('stops a mod owner soft deleting a comment staff have ruled on', function (): void {
        $modOwner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $modOwner->id]);
        $comment = Comment::factory()->for($mod, 'commentable')->create([
            'staff_moderated_at' => now(),
        ]);

        expect($this->policy->modOwnerSoftDelete($modOwner, $comment))->toBeFalse();
    });

    it('stops a mod owner restoring a comment staff have ruled on, even one they deleted', function (): void {
        $modOwner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $modOwner->id]);
        $comment = Comment::factory()->for($mod, 'commentable')->create([
            'deleted_at' => now(),
            'deleted_by' => $modOwner->id,
            'staff_moderated_at' => now(),
        ]);

        expect($this->policy->modOwnerRestore($modOwner, $comment))->toBeFalse();
    });

    it('stops a mod owner re-pinning a comment staff have ruled on', function (): void {
        $modOwner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $modOwner->id]);
        $comment = Comment::factory()->for($mod, 'commentable')->create([
            'staff_moderated_at' => now(),
        ]);

        expect($this->policy->pin($modOwner, $comment))->toBeFalse();
    });

    it('stops a mod owner unpinning their own pin once staff have ruled', function (): void {
        $modOwner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $modOwner->id]);
        $comment = Comment::factory()->for($mod, 'commentable')->create([
            'pinned_at' => now(),
            'pinned_by' => $modOwner->id,
            'staff_moderated_at' => now(),
        ]);

        expect($this->policy->unpin($modOwner, $comment))->toBeFalse();
    });

    it('stops an addon owner pinning a comment staff have ruled on', function (): void {
        $addonOwner = User::factory()->create();
        $addon = Addon::factory()->create(['owner_id' => $addonOwner->id]);
        $comment = Comment::factory()->for($addon, 'commentable')->create([
            'staff_moderated_at' => now(),
        ]);

        expect($this->policy->pin($addonOwner, $comment))->toBeFalse();
    });

    it('stops a member, not just the owner', function (): void {
        $modAuthor = User::factory()->create();
        $mod = Mod::factory()->create();
        $mod->addCollaborator($modAuthor, [CollaboratorPermission::ModerateComments, CollaboratorPermission::PinComments]);

        $comment = Comment::factory()->for($mod, 'commentable')->create([
            'staff_moderated_at' => now(),
        ]);

        expect($this->policy->modOwnerSoftDelete($modAuthor, $comment))->toBeFalse()
            ->and($this->policy->pin($modAuthor, $comment))->toBeFalse();
    });

    it('does not restrict moderators or administrators', function (): void {
        $mod = Mod::factory()->create();
        $comment = Comment::factory()->for($mod, 'commentable')->create([
            'pinned_at' => now(),
            'pinned_by' => User::factory()->create()->id,
            'staff_moderated_at' => now(),
        ]);

        expect($this->policy->pin($this->moderator, $comment))->toBeTrue()
            ->and($this->policy->unpin($this->moderator, $comment))->toBeTrue()
            ->and($this->policy->pin($this->admin, $comment))->toBeTrue()
            ->and($this->policy->unpin($this->admin, $comment))->toBeTrue();
    });

    it('leaves untouched comments fully available to the content owner', function (): void {
        $modOwner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $modOwner->id]);
        $comment = Comment::factory()->for($mod, 'commentable')->create([
            'staff_moderated_at' => null,
        ]);

        expect($this->policy->modOwnerSoftDelete($modOwner, $comment))->toBeTrue()
            ->and($this->policy->pin($modOwner, $comment))->toBeTrue();
    });
});

describe('unpin Policy Method', function (): void {
    it('returns false when the comment is not pinned', function (): void {
        $modOwner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $modOwner->id]);
        $comment = Comment::factory()->for($mod, 'commentable')->create();

        expect($this->policy->unpin($modOwner, $comment))->toBeFalse();
    });

    it('returns true for a mod owner undoing their own pin', function (): void {
        $modOwner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $modOwner->id]);
        $comment = Comment::factory()->for($mod, 'commentable')->create([
            'pinned_at' => now(),
            'pinned_by' => $modOwner->id,
        ]);

        expect($this->policy->unpin($modOwner, $comment))->toBeTrue();
    });

    it('returns false for a mod owner undoing a moderator pin', function (): void {
        $modOwner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $modOwner->id]);
        $comment = Comment::factory()->for($mod, 'commentable')->create([
            'pinned_at' => now(),
            'pinned_by' => $this->moderator->id,
        ]);

        expect($this->policy->pin($modOwner, $comment))->toBeTrue()
            ->and($this->policy->unpin($modOwner, $comment))->toBeFalse();
    });

    it('returns false for a member with PinComments undoing a moderator pin', function (): void {
        $modAuthor = User::factory()->create();
        $mod = Mod::factory()->create();
        $mod->addCollaborator($modAuthor, [CollaboratorPermission::PinComments]);

        $comment = Comment::factory()->for($mod, 'commentable')->create([
            'pinned_at' => now(),
            'pinned_by' => $this->moderator->id,
        ]);

        expect($this->policy->unpin($modAuthor, $comment))->toBeFalse();
    });

    it('returns false for a mod owner when the pin predates pinned_by', function (): void {
        $modOwner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $modOwner->id]);
        $comment = Comment::factory()->for($mod, 'commentable')->create([
            'pinned_at' => now(),
            'pinned_by' => null,
        ]);

        expect($this->policy->unpin($modOwner, $comment))->toBeFalse();
    });

    it('returns true for moderators undoing any pin', function (): void {
        $modOwner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $modOwner->id]);
        $comment = Comment::factory()->for($mod, 'commentable')->create([
            'pinned_at' => now(),
            'pinned_by' => $modOwner->id,
        ]);

        expect($this->policy->unpin($this->moderator, $comment))->toBeTrue()
            ->and($this->policy->unpin($this->admin, $comment))->toBeTrue();
    });

    it('returns false for users with no pin rights on the content', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create([
            'pinned_at' => now(),
            'pinned_by' => $this->user->id,
        ]);

        expect($this->policy->unpin($this->user, $comment))->toBeFalse();
    });

    it('returns true for an addon owner undoing their own pin', function (): void {
        $addonOwner = User::factory()->create();
        $addon = Addon::factory()->create(['owner_id' => $addonOwner->id]);
        $comment = Comment::factory()->for($addon, 'commentable')->create([
            'pinned_at' => now(),
            'pinned_by' => $addonOwner->id,
        ]);

        expect($this->policy->unpin($addonOwner, $comment))->toBeTrue();
    });

    it('returns false for an addon owner undoing a moderator pin', function (): void {
        $addonOwner = User::factory()->create();
        $addon = Addon::factory()->create(['owner_id' => $addonOwner->id]);
        $comment = Comment::factory()->for($addon, 'commentable')->create([
            'pinned_at' => now(),
            'pinned_by' => $this->moderator->id,
        ]);

        expect($this->policy->pin($addonOwner, $comment))->toBeTrue()
            ->and($this->policy->unpin($addonOwner, $comment))->toBeFalse();
    });
});

describe('viewStaffActions Policy Method', function (): void {
    it('returns false for guests', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create();

        expect($this->policy->viewStaffActions(null, $comment))->toBeFalse();
    });

    it('returns false for regular users', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create();

        expect($this->policy->viewStaffActions($this->user, $comment))->toBeFalse();
    });

    it('returns false for mod owners who are not staff', function (): void {
        $modOwner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $modOwner->id]);
        $comment = Comment::factory()->for($mod, 'commentable')->create();

        expect($this->policy->viewActions($modOwner, $comment))->toBeTrue()
            ->and($this->policy->viewStaffActions($modOwner, $comment))->toBeFalse();
    });

    it('returns false for members who are not staff', function (): void {
        $modAuthor = User::factory()->create();
        $mod = Mod::factory()->create();
        $mod->addCollaborator($modAuthor, CollaboratorPermission::applicableTo($mod));

        $comment = Comment::factory()->for($mod, 'commentable')->create();

        expect($this->policy->viewStaffActions($modAuthor, $comment))->toBeFalse();
    });

    it('returns true for moderators', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create();

        expect($this->policy->viewStaffActions($this->moderator, $comment))->toBeTrue();
    });

    it('returns true for administrators', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create();

        expect($this->policy->viewStaffActions($this->admin, $comment))->toBeTrue();
    });

    it('returns true for a mod owner who is also staff', function (): void {
        $mod = Mod::factory()->create(['owner_id' => $this->moderator->id]);
        $comment = Comment::factory()->for($mod, 'commentable')->create();

        expect($this->policy->viewStaffActions($this->moderator, $comment))->toBeTrue();
    });
});

describe('viewActions Policy Method', function (): void {
    it('returns false for guests', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create();

        expect($this->policy->viewActions(null, $comment))->toBeFalse();
    });

    it('returns false for users with unverified email', function (): void {
        $unverifiedUser = User::factory()->unverified()->create();
        $comment = Comment::factory()->for($this->mod, 'commentable')->create();

        expect($this->policy->viewActions($unverifiedUser, $comment))->toBeFalse();
    });

    it('returns true for moderators', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create();

        expect($this->policy->viewActions($this->moderator, $comment))->toBeTrue();
    });

    it('returns true for admins', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create();

        expect($this->policy->viewActions($this->admin, $comment))->toBeTrue();
    });

    it('returns false for regular users who are not mod owners or authors', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create();

        expect($this->policy->viewActions($this->user, $comment))->toBeFalse();
    });

    it('returns true for mod owners', function (): void {
        $modOwner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $modOwner->id]);
        $comment = Comment::factory()->for($mod, 'commentable')->create();

        expect($this->policy->viewActions($modOwner, $comment))->toBeTrue();
    });

    it('returns false for mod owners on different mods', function (): void {
        $modOwner = User::factory()->create();
        $mod1 = Mod::factory()->create(['owner_id' => $modOwner->id]);
        $mod2 = Mod::factory()->create();
        $comment = Comment::factory()->for($mod2, 'commentable')->create();

        expect($this->policy->viewActions($modOwner, $comment))->toBeFalse();
    });

    it('returns true for profile owners on their own profile comments', function (): void {
        $profileOwner = User::factory()->create();
        $commenter = User::factory()->create();

        $comment = Comment::factory()->create([
            'commentable_type' => User::class,
            'commentable_id' => $profileOwner->id,
            'user_id' => $commenter->id,
        ]);

        expect($this->policy->viewActions($profileOwner, $comment))->toBeTrue();
    });

    it('returns false for users on other users profile comments', function (): void {
        $profileOwner = User::factory()->create();
        $otherUser = User::factory()->create();
        $commenter = User::factory()->create();

        $comment = Comment::factory()->create([
            'commentable_type' => User::class,
            'commentable_id' => $profileOwner->id,
            'user_id' => $commenter->id,
        ]);

        expect($this->policy->viewActions($otherUser, $comment))->toBeFalse();
    });

    it('returns true for administrators who own the mod', function (): void {
        $mod = Mod::factory()->create(['owner_id' => $this->admin->id]);
        $comment = Comment::factory()->for($mod, 'commentable')->create();

        expect($this->policy->viewActions($this->admin, $comment))->toBeTrue();
    });

    it('returns true for moderators who are members', function (): void {
        $mod = Mod::factory()->create();
        $mod->addCollaborator($this->moderator, [CollaboratorPermission::ViewStats]);

        $comment = Comment::factory()->for($mod, 'commentable')->create();

        expect($this->policy->viewActions($this->moderator, $comment))->toBeTrue();
    });

    it('returns true for administrators who own the profile being commented on', function (): void {
        $comment = Comment::factory()->create([
            'commentable_type' => User::class,
            'commentable_id' => $this->admin->id,
            'user_id' => $this->user->id,
        ]);

        expect($this->policy->viewActions($this->admin, $comment))->toBeTrue();
    });

    it('returns true for addon owners', function (): void {
        $addonOwner = User::factory()->create();
        $addon = Addon::factory()->create(['owner_id' => $addonOwner->id]);
        $comment = Comment::factory()->for($addon, 'commentable')->create();

        expect($this->policy->viewActions($addonOwner, $comment))->toBeTrue();
    });

    it('returns false for addon owners on different addons', function (): void {
        $addonOwner = User::factory()->create();
        $addon1 = Addon::factory()->create(['owner_id' => $addonOwner->id]);
        $addon2 = Addon::factory()->create();
        $comment = Comment::factory()->for($addon2, 'commentable')->create();

        expect($this->policy->viewActions($addonOwner, $comment))->toBeFalse();
    });
});

describe('modOwnerSoftDelete Policy Method for Addons', function (): void {
    it('returns true for addon owners', function (): void {
        $addonOwner = User::factory()->create();
        $addon = Addon::factory()->create(['owner_id' => $addonOwner->id]);
        $comment = Comment::factory()->for($addon, 'commentable')->create();

        expect($this->policy->modOwnerSoftDelete($addonOwner, $comment))->toBeTrue();
    });

    it('returns false for addon owners on different addons', function (): void {
        $addonOwner = User::factory()->create();
        $addon1 = Addon::factory()->create(['owner_id' => $addonOwner->id]);
        $addon2 = Addon::factory()->create();
        $comment = Comment::factory()->for($addon2, 'commentable')->create();

        expect($this->policy->modOwnerSoftDelete($addonOwner, $comment))->toBeFalse();
    });

    it('returns false for addon owners trying to delete comments made by administrators', function (): void {
        $addonOwner = User::factory()->create();
        $addon = Addon::factory()->create(['owner_id' => $addonOwner->id]);
        $comment = Comment::factory()->for($addon, 'commentable')->create([
            'user_id' => $this->admin->id,
        ]);

        expect($this->policy->modOwnerSoftDelete($addonOwner, $comment))->toBeFalse();
    });

    it('returns false for addon owners trying to delete comments made by moderators', function (): void {
        $addonOwner = User::factory()->create();
        $addon = Addon::factory()->create(['owner_id' => $addonOwner->id]);
        $comment = Comment::factory()->for($addon, 'commentable')->create([
            'user_id' => $this->moderator->id,
        ]);

        expect($this->policy->modOwnerSoftDelete($addonOwner, $comment))->toBeFalse();
    });

    it('returns false for already deleted addon comments', function (): void {
        $addonOwner = User::factory()->create();
        $addon = Addon::factory()->create(['owner_id' => $addonOwner->id]);
        $comment = Comment::factory()->for($addon, 'commentable')->create([
            'deleted_at' => now(),
        ]);

        expect($this->policy->modOwnerSoftDelete($addonOwner, $comment))->toBeFalse();
    });
});

describe('modOwnerRestore Policy Method for Addons', function (): void {
    it('returns true for addon owners on addon comments they deleted themselves', function (): void {
        $addonOwner = User::factory()->create();
        $addon = Addon::factory()->create(['owner_id' => $addonOwner->id]);
        $comment = Comment::factory()->for($addon, 'commentable')->create([
            'deleted_at' => now(),
            'deleted_by' => $addonOwner->id,
        ]);

        expect($this->policy->modOwnerRestore($addonOwner, $comment))->toBeTrue();
    });

    it('returns false for addon owners on non-deleted addon comments', function (): void {
        $addonOwner = User::factory()->create();
        $addon = Addon::factory()->create(['owner_id' => $addonOwner->id]);
        $comment = Comment::factory()->for($addon, 'commentable')->create();

        expect($this->policy->modOwnerRestore($addonOwner, $comment))->toBeFalse();
    });

    it('returns false for addon owners trying to restore deleted comments made by administrators', function (): void {
        $addonOwner = User::factory()->create();
        $addon = Addon::factory()->create(['owner_id' => $addonOwner->id]);
        $comment = Comment::factory()->for($addon, 'commentable')->create([
            'user_id' => $this->admin->id,
            'deleted_at' => now(),
        ]);

        expect($this->policy->modOwnerRestore($addonOwner, $comment))->toBeFalse();
    });

    it('returns false for addon owners trying to restore deleted comments made by moderators', function (): void {
        $addonOwner = User::factory()->create();
        $addon = Addon::factory()->create(['owner_id' => $addonOwner->id]);
        $comment = Comment::factory()->for($addon, 'commentable')->create([
            'user_id' => $this->moderator->id,
            'deleted_at' => now(),
        ]);

        expect($this->policy->modOwnerRestore($addonOwner, $comment))->toBeFalse();
    });
});

describe('update Policy Method', function (): void {
    it('allows the author to edit a clean comment', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create([
            'user_id' => $this->user->id,
            'spam_status' => SpamStatus::CLEAN,
        ]);

        expect($this->policy->update($this->user, $comment))->toBeTrue();
    });

    it('allows the author to edit a pending comment', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create([
            'user_id' => $this->user->id,
            'spam_status' => SpamStatus::PENDING,
        ]);

        expect($this->policy->update($this->user, $comment))->toBeTrue();
    });

    it('blocks the author from editing a spam-flagged comment', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create([
            'user_id' => $this->user->id,
            'spam_status' => SpamStatus::SPAM,
        ]);

        expect($this->policy->update($this->user, $comment))->toBeFalse();
    });

    it('blocks non-authors from editing', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create([
            'user_id' => $this->user->id,
            'spam_status' => SpamStatus::CLEAN,
        ]);

        expect($this->policy->update($this->otherUser, $comment))->toBeFalse();
    });
});

describe('report Policy Method', function (): void {
    it('returns false for the comment author', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create([
            'user_id' => $this->user->id,
        ]);

        expect($this->policy->report($this->user, $comment))->toBeFalse();
    });

    it('returns true for a user who is not the comment author', function (): void {
        $comment = Comment::factory()->for($this->mod, 'commentable')->create([
            'user_id' => $this->otherUser->id,
        ]);

        expect($this->policy->report($this->user, $comment))->toBeTrue();
    });
});

describe('checkForSpam Policy Method', function (): void {
    it('returns false when Akismet is disabled even for moderators', function (): void {
        Config::set('akismet.enabled', false);

        $comment = Comment::factory()->for($this->mod, 'commentable')->create([
            'user_id' => $this->user->id,
            'spam_status' => SpamStatus::CLEAN,
        ]);

        expect($this->policy->checkForSpam($this->moderator, $comment))->toBeFalse()
            ->and($this->policy->checkForSpam($this->admin, $comment))->toBeFalse();
    });

    it('returns true for moderators when Akismet is enabled and recheck attempts remain', function (): void {
        Config::set('akismet.enabled', true);

        $comment = Comment::factory()->for($this->mod, 'commentable')->create([
            'user_id' => $this->user->id,
            'spam_status' => SpamStatus::CLEAN,
            'spam_recheck_count' => 0,
        ]);

        expect($this->policy->checkForSpam($this->moderator, $comment))->toBeTrue()
            ->and($this->policy->checkForSpam($this->admin, $comment))->toBeTrue();
    });

    it('returns false for regular users even when Akismet is enabled', function (): void {
        Config::set('akismet.enabled', true);

        $comment = Comment::factory()->for($this->mod, 'commentable')->create([
            'user_id' => $this->user->id,
            'spam_status' => SpamStatus::CLEAN,
        ]);

        expect($this->policy->checkForSpam($this->user, $comment))->toBeFalse();
    });
});

describe('pin authorization', function (): void {
    it('allows mod owners, members with PinComments, moderators, and admins to pin comments', function (): void {
        $owner = User::factory()->create();
        $author = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        ModVersion::factory()->recycle($mod)->create();
        $mod->addCollaborator($author, [CollaboratorPermission::PinComments]);

        $moderator = User::factory()->moderator()->create();
        $admin = User::factory()->admin()->create();

        $comment = Comment::factory()->create([
            'commentable_id' => $mod->id,
            'commentable_type' => Mod::class,
        ]);

        expect($owner->can('pin', $comment))->toBeTrue()
            ->and($author->can('pin', $comment))->toBeTrue()
            ->and($moderator->can('pin', $comment))->toBeTrue()
            ->and($admin->can('pin', $comment))->toBeTrue();
    });

    it('prevents regular users from pinning comments', function (): void {
        $user = User::factory()->create();
        $mod = Mod::factory()->create();
        ModVersion::factory()->recycle($mod)->create();

        $comment = Comment::factory()->create([
            'commentable_id' => $mod->id,
            'commentable_type' => Mod::class,
        ]);

        expect($user->can('pin', $comment))->toBeFalse();
    });

    it('prevents pinning reply comments', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        ModVersion::factory()->recycle($mod)->create();

        $rootComment = Comment::factory()->create([
            'commentable_id' => $mod->id,
            'commentable_type' => Mod::class,
        ]);

        $replyComment = Comment::factory()->create([
            'commentable_id' => $mod->id,
            'commentable_type' => Mod::class,
            'parent_id' => $rootComment->id,
            'root_id' => $rootComment->id,
        ]);

        $moderator = User::factory()->moderator()->create();

        // Root comment should be pinnable
        expect($owner->can('pin', $rootComment))->toBeTrue();
        expect($moderator->can('pin', $rootComment))->toBeTrue();

        // Reply comment should not be pinnable
        expect($owner->can('pin', $replyComment))->toBeFalse();
        expect($moderator->can('pin', $replyComment))->toBeFalse();

        // Reply comment should not show the owner pin action
        expect($owner->can('showOwnerPinAction', $replyComment))->toBeFalse();
    });

    it('allows mod owners, members with PinComments, moderators, and admins to pin (unpin) soft-deleted comments', function (): void {
        $owner = User::factory()->create();
        $author = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        ModVersion::factory()->recycle($mod)->create();
        $mod->addCollaborator($author, [CollaboratorPermission::PinComments]);

        $moderator = User::factory()->moderator()->create();
        $admin = User::factory()->admin()->create();

        $comment = Comment::factory()->create([
            'commentable_id' => $mod->id,
            'commentable_type' => Mod::class,
            'pinned_at' => now(),
            'deleted_at' => now(),
        ]);

        expect($comment->isPinned())->toBeTrue()
            ->and($comment->isDeleted())->toBeTrue();

        // All privileged users should still be able to unpin a soft-deleted comment
        expect($owner->can('pin', $comment))->toBeTrue();
        expect($author->can('pin', $comment))->toBeTrue()
            ->and($moderator->can('pin', $comment))->toBeTrue()
            ->and($admin->can('pin', $comment))->toBeTrue();
    });

    it('grants pin permission on a deleted comment so it can be unpinned', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        ModVersion::factory()->recycle($mod)->create();

        $comment = Comment::factory()->create([
            'commentable_id' => $mod->id,
            'commentable_type' => Mod::class,
            'deleted_at' => now(),
        ]);

        // Comment is deleted but not pinned; owner retains pin permission (used for unpinning in the UI).
        expect($comment->isDeleted())->toBeTrue();
        expect($comment->isPinned())->toBeFalse()
            ->and($owner->can('pin', $comment))->toBeTrue();
    });

    it('shows owner pin actions only to mod owners and members with PinComments', function (): void {
        $owner = User::factory()->create();
        $author = User::factory()->create();
        $regularUser = User::factory()->create();
        $moderator = User::factory()->moderator()->create();

        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        ModVersion::factory()->recycle($mod)->create();
        $mod->addCollaborator($author, [CollaboratorPermission::PinComments]);

        $comment = Comment::factory()->create([
            'commentable_id' => $mod->id,
            'commentable_type' => Mod::class,
        ]);

        // Mod owner and author should see the owner pin action
        expect($owner->can('showOwnerPinAction', $comment))->toBeTrue();
        expect($author->can('showOwnerPinAction', $comment))->toBeTrue();

        // Regular user should not see the owner pin action
        expect($regularUser->can('showOwnerPinAction', $comment))->toBeFalse();

        // Moderator should not see the owner pin action (they use the moderation dropdown)
        expect($moderator->can('showOwnerPinAction', $comment))->toBeFalse();
    });

    it('allows addon owners and members with PinComments to pin a root addon comment', function (): void {
        $owner = User::factory()->create();
        $author = User::factory()->create();
        $addon = Addon::factory()->create(['owner_id' => $owner->id]);
        $addon->addCollaborator($author, [CollaboratorPermission::PinComments]);

        $comment = Comment::factory()->for($addon, 'commentable')->create();

        expect($owner->can('pin', $comment))->toBeTrue()
            ->and($author->can('pin', $comment))->toBeTrue();
    });

    it('prevents regular users and owners of a different addon from pinning an addon comment', function (): void {
        $otherOwner = User::factory()->create();
        Addon::factory()->create(['owner_id' => $otherOwner->id]);
        $comment = Comment::factory()->for(Addon::factory()->create(), 'commentable')->create();

        expect($this->user->can('pin', $comment))->toBeFalse()
            ->and($otherOwner->can('pin', $comment))->toBeFalse();
    });

    it('prevents pinning addon reply comments', function (): void {
        $owner = User::factory()->create();
        $addon = Addon::factory()->create(['owner_id' => $owner->id]);
        $root = Comment::factory()->for($addon, 'commentable')->create();
        $reply = Comment::factory()->for($addon, 'commentable')->create([
            'parent_id' => $root->id,
            'root_id' => $root->id,
        ]);

        expect($owner->can('pin', $root))->toBeTrue()
            ->and($owner->can('pin', $reply))->toBeFalse()
            ->and($owner->can('showOwnerPinAction', $reply))->toBeFalse();
    });

    it('shows owner pin actions only to addon owners and members with PinComments', function (): void {
        $owner = User::factory()->create();
        $author = User::factory()->create();
        $addon = Addon::factory()->create(['owner_id' => $owner->id]);
        $addon->addCollaborator($author, [CollaboratorPermission::PinComments]);

        $comment = Comment::factory()->for($addon, 'commentable')->create();

        expect($owner->can('showOwnerPinAction', $comment))->toBeTrue()
            ->and($author->can('showOwnerPinAction', $comment))->toBeTrue()
            ->and($this->user->can('showOwnerPinAction', $comment))->toBeFalse()
            ->and($this->moderator->can('showOwnerPinAction', $comment))->toBeFalse();
    });
});

describe('pin ordering', function (): void {
    it('displays pinned comments first then newest unpinned', function (): void {
        $mod = Mod::factory()->create();
        ModVersion::factory()->recycle($mod)->create();

        // Create comments with different timestamps
        $oldComment = Comment::factory()->create([
            'commentable_id' => $mod->id,
            'commentable_type' => Mod::class,
            'created_at' => now()->subDays(3),
        ]);

        $newComment = Comment::factory()->create([
            'commentable_id' => $mod->id,
            'commentable_type' => Mod::class,
            'created_at' => now()->subDay(),
        ]);

        $pinnedComment = Comment::factory()->create([
            'commentable_id' => $mod->id,
            'commentable_type' => Mod::class,
            'created_at' => now()->subDays(2),
            'pinned_at' => now()->subHour(),
        ]);

        // Get root comments with ordering (rootComments() includes pinned ordering)
        $comments = $mod->rootComments()->get();

        // Pinned comment should be first (non-null pinned_at should come first)
        expect($comments->first()->id)->toBe($pinnedComment->id);

        // Then newest unpinned comment, then oldest unpinned comment
        expect($comments->get(1)->id)->toBe($newComment->id);
        expect($comments->get(2)->id)->toBe($oldComment->id);
    });

    it('orders multiple pinned comments by pin time', function (): void {
        $mod = Mod::factory()->create();
        ModVersion::factory()->recycle($mod)->create();

        // Create pinned comments with different pin times
        $firstPinned = Comment::factory()->create([
            'commentable_id' => $mod->id,
            'commentable_type' => Mod::class,
            'pinned_at' => now()->subHours(3),
        ]);

        $secondPinned = Comment::factory()->create([
            'commentable_id' => $mod->id,
            'commentable_type' => Mod::class,
            'pinned_at' => now()->subHours(2),
        ]);

        $latestPinned = Comment::factory()->create([
            'commentable_id' => $mod->id,
            'commentable_type' => Mod::class,
            'pinned_at' => now()->subHour(),
        ]);

        // Get root comments with ordering (rootComments() includes pinned ordering)
        $comments = $mod->rootComments()->get();

        // Latest pinned should be first
        expect($comments->get(0)->id)->toBe($latestPinned->id);
        expect($comments->get(1)->id)->toBe($secondPinned->id)
            ->and($comments->get(2)->id)->toBe($firstPinned->id);
    });
});

describe('create Policy Method reply blocking', function (): void {
    it('allows replying when there is no block relationship with the parent author', function (): void {
        $parentComment = Comment::factory()->for($this->mod, 'commentable')->create([
            'user_id' => $this->otherUser->id,
        ]);

        expect($this->policy->create($this->user, $this->mod, $parentComment))->toBeTrue();
    });

    it('denies replying when the replier has blocked the parent comment author', function (): void {
        $parentComment = Comment::factory()->for($this->mod, 'commentable')->create([
            'user_id' => $this->otherUser->id,
        ]);

        $this->user->block($this->otherUser);

        expect($this->policy->create($this->user, $this->mod, $parentComment))->toBeFalse();
    });

    it('denies replying when the parent comment author has blocked the replier', function (): void {
        $parentComment = Comment::factory()->for($this->mod, 'commentable')->create([
            'user_id' => $this->otherUser->id,
        ]);

        $this->otherUser->block($this->user);

        expect($this->policy->create($this->user, $this->mod, $parentComment))->toBeFalse();
    });

    it('allows replying to your own comment regardless of other block relationships', function (): void {
        $parentComment = Comment::factory()->for($this->mod, 'commentable')->create([
            'user_id' => $this->user->id,
        ]);

        $this->user->block($this->otherUser);

        expect($this->policy->create($this->user, $this->mod, $parentComment))->toBeTrue();
    });

    it('ignores block relationships for root comments without a parent', function (): void {
        $this->user->block($this->otherUser);

        expect($this->policy->create($this->user, $this->mod))->toBeTrue();
    });
});

describe('create Policy Method addon owner blocking', function (): void {
    it('allows commenting on an addon when there is no block relationship with the owner', function (): void {
        expect($this->policy->create($this->user, $this->addon))->toBeTrue();
    });

    it('denies commenting on an addon when the commenter has blocked the owner', function (): void {
        $this->user->block($this->addon->owner);

        expect($this->policy->create($this->user, $this->addon))->toBeFalse();
    });

    it('denies commenting on an addon when the owner has blocked the commenter', function (): void {
        $this->addon->owner->block($this->user);

        expect($this->policy->create($this->user, $this->addon))->toBeFalse();
    });
});

dataset('commentable team subjects', [
    'mod' => fn (): Mod => Mod::factory()->create(),
    'addon' => fn (): Addon => Addon::factory()->create(),
]);

describe('team boxes on mod and addon comments', function (): void {
    it('lets a member with PinComments pin and see the owner pin action', function (Mod|Addon $subject): void {
        $comment = Comment::factory()->for($subject, 'commentable')->create();
        $roles = collaboratorRoles($subject, CollaboratorPermission::PinComments);

        expect(rolesAllowed($roles, 'pin', $comment))->toBe([
            'owner' => true, 'holder' => true, 'member' => false, 'invitee' => false,
            'stranger' => false, 'moderator' => true, 'admin' => true,
        ])->and(rolesAllowed($roles, 'showOwnerPinAction', $comment))->toBe([
            'owner' => true, 'holder' => true, 'member' => false, 'invitee' => false,
            'stranger' => false, 'moderator' => false, 'admin' => false,
        ]);
    })->with('commentable team subjects');

    it('lets a member with ModerateComments soft-delete, and restore their own deletion', function (Mod|Addon $subject): void {
        $comment = Comment::factory()->for($subject, 'commentable')->create();
        $roles = collaboratorRoles($subject, CollaboratorPermission::ModerateComments);
        $expected = [
            'owner' => true, 'holder' => true, 'member' => false, 'invitee' => false,
            'stranger' => false, 'moderator' => false, 'admin' => false,
        ];

        expect(rolesAllowed($roles, 'modOwnerSoftDelete', $comment))->toBe($expected);

        $comment->deleted_at = now();
        $restorable = array_map(function (User $user) use ($comment): bool {
            $comment->deleted_by = $user->id;

            return $this->policy->modOwnerRestore($user, $comment);
        }, $roles);

        expect($restorable)->toBe($expected);
    })->with('commentable team subjects');

    it('shows the comment menu to a member holding any comment box', function (Mod|Addon $subject, CollaboratorPermission $box): void {
        $comment = Comment::factory()->for($subject, 'commentable')->create();
        $roles = collaboratorRoles($subject, $box);
        $roles['neither'] = User::factory()->create();
        $commentBoxes = [CollaboratorPermission::PinComments, CollaboratorPermission::ModerateComments, CollaboratorPermission::BanFromComments];
        $subject->addCollaborator($roles['neither'], array_values(array_filter(
            CollaboratorPermission::applicableTo($subject),
            fn (CollaboratorPermission $permission): bool => ! in_array($permission, $commentBoxes, true),
        )));

        expect(rolesAllowed($roles, 'viewActions', $comment))->toBe([
            'owner' => true, 'holder' => true, 'member' => true, 'invitee' => false,
            'stranger' => false, 'moderator' => true, 'admin' => true, 'neither' => false,
        ]);
    })->with('commentable team subjects')->with([
        'PinComments' => [CollaboratorPermission::PinComments],
        'ModerateComments' => [CollaboratorPermission::ModerateComments],
        'BanFromComments' => [CollaboratorPermission::BanFromComments],
    ]);

    it('shows comments on a mod with comments disabled to every member, whatever their boxes, but not to a pending invitee', function (): void {
        $mod = Mod::factory()->create(['comments_disabled' => true]);
        $comment = Comment::factory()->for($mod, 'commentable')->create(['spam_status' => SpamStatus::CLEAN]);

        expect(rolesAllowed(collaboratorRoles($mod, CollaboratorPermission::ViewStats), 'view', $comment))->toBe([
            'owner' => true, 'holder' => true, 'member' => true, 'invitee' => false,
            'stranger' => false, 'moderator' => true, 'admin' => true,
        ]);
    });
});

describe('comment bans', function (): void {
    it('a ban on a mod does not stop commenting on its addons', function (): void {
        $addon = Addon::factory()->create();
        $addonComment = Comment::factory()->for($addon, 'commentable')->create(['user_id' => $this->user->id]);

        CommentBan::factory()->for($addon->mod, 'bannable')->create(['user_id' => $this->user->id]);

        expect($this->policy->create($this->user, $addon->mod))->toBeFalse()
            ->and($this->policy->create($this->user, $addon))->toBeTrue()
            ->and($this->policy->update($this->user, $addonComment))->toBeTrue();
    });

    it('a ban on an addon does not stop commenting on its mod', function (): void {
        $addon = Addon::factory()->create();
        $modComment = Comment::factory()->for($addon->mod, 'commentable')->create(['user_id' => $this->user->id]);

        CommentBan::factory()->for($addon, 'bannable')->create(['user_id' => $this->user->id]);

        expect($this->policy->create($this->user, $addon))->toBeFalse()
            ->and($this->policy->create($this->user, $addon->mod))->toBeTrue()
            ->and($this->policy->update($this->user, $modComment))->toBeTrue();
    });

    it('refuses replies and edits while banned', function (Mod|Addon $subject): void {
        $own = Comment::factory()->for($subject, 'commentable')->create(['user_id' => $this->user->id]);
        $others = Comment::factory()->for($subject, 'commentable')->create(['user_id' => $this->otherUser->id]);

        expect($this->policy->create($this->user, $subject, $others))->toBeTrue()
            ->and($this->policy->update($this->user, $own))->toBeTrue();

        CommentBan::factory()->for($subject, 'bannable')->create(['user_id' => $this->user->id]);

        expect($this->policy->create($this->user, $subject))->toBeFalse()
            ->and($this->policy->create($this->user, $subject, $others))->toBeFalse()
            ->and($this->policy->update($this->user, $own))->toBeFalse();
    })->with('commentable team subjects');

    it('allows commenting again once the ban expires', function (Mod|Addon $subject): void {
        $own = Comment::factory()->for($subject, 'commentable')->create(['user_id' => $this->user->id]);

        CommentBan::factory()->for($subject, 'bannable')->expired()->create(['user_id' => $this->user->id]);

        expect($this->policy->create($this->user, $subject))->toBeTrue()
            ->and($this->policy->update($this->user, $own))->toBeTrue();
    })->with('commentable team subjects');

    it('lets someone banned and later made a collaborator or a moderator comment again', function (Mod|Addon $subject): void {
        $member = User::factory()->create();
        $promoted = User::factory()->create();
        $memberComment = Comment::factory()->for($subject, 'commentable')->create(['user_id' => $member->id]);
        $promotedComment = Comment::factory()->for($subject, 'commentable')->create(['user_id' => $promoted->id]);
        CommentBan::factory()->for($subject, 'bannable')->create(['user_id' => $member->id]);
        CommentBan::factory()->for($subject, 'bannable')->create(['user_id' => $promoted->id]);

        expect($this->policy->create($member, $subject))->toBeFalse()
            ->and($this->policy->create($promoted, $subject))->toBeFalse();

        $subject->addCollaborator($member, []);
        $promoted->update(['user_role_id' => User::factory()->moderator()->make()->user_role_id]);
        $promoted = $promoted->fresh();

        expect($this->policy->create($member, $subject))->toBeTrue()
            ->and($this->policy->update($member, $memberComment->fresh()))->toBeTrue()
            ->and($this->policy->create($promoted, $subject))->toBeTrue()
            ->and($this->policy->update($promoted, $promotedComment->fresh()))->toBeTrue();
    })->with('commentable team subjects');

    it('offers Ban from commenting only to those who can ban the author, until the author is banned', function (Mod|Addon $subject): void {
        $comment = Comment::factory()->for($subject, 'commentable')->create(['user_id' => $this->user->id]);
        $roles = collaboratorRoles($subject, CollaboratorPermission::BanFromComments);

        expect(rolesAllowed($roles, 'banFromCommenting', $comment))->toBe([
            'owner' => true, 'holder' => true, 'member' => false, 'invitee' => false,
            'stranger' => false, 'moderator' => true, 'admin' => true,
        ]);

        CommentBan::factory()->for($subject, 'bannable')->create(['user_id' => $this->user->id]);

        expect(array_filter(rolesAllowed($roles, 'banFromCommenting', $comment->fresh())))->toBeEmpty();
    })->with('commentable team subjects');

    it("never offers Ban from commenting on a team member's comment, or outside mods and addons", function (): void {
        $mod = Mod::factory()->create();
        $member = User::factory()->create();
        $mod->addCollaborator($member, []);
        $memberComment = Comment::factory()->for($mod, 'commentable')->create(['user_id' => $member->id]);
        $ownerComment = Comment::factory()->for($mod, 'commentable')->create(['user_id' => $mod->owner_id]);
        $profileComment = Comment::factory()->create([
            'commentable_type' => User::class,
            'commentable_id' => $this->otherUser->id,
            'user_id' => $this->user->id,
        ]);

        expect($this->policy->banFromCommenting($this->admin, $memberComment))->toBeFalse()
            ->and($this->policy->banFromCommenting($this->admin, $ownerComment))->toBeFalse()
            ->and($this->policy->banFromCommenting($this->admin, $profileComment))->toBeFalse();
    });

    it('refuses an edit when the mod or addon behind the comment no longer resolves', function (Mod|Addon $subject): void {
        $own = Comment::factory()->for($subject, 'commentable')->create(['user_id' => $this->user->id]);
        $subject->update(['published_at' => null]);

        $this->actingAs($this->user);
        $comment = Comment::query()->findOrFail($own->id);

        expect($comment->commentable)->toBeNull()
            ->and($this->policy->update($this->user, $comment))->toBeFalse();
    })->with('commentable team subjects');
});
