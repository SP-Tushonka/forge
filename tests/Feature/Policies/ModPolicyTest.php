<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\User;
use App\Policies\ModPolicy;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();

    $this->user = User::factory()->create();
    $this->moderator = User::factory()->moderator()->create();
    $this->admin = User::factory()->admin()->create();
    $this->policy = new ModPolicy;
});

describe('viewAny', function (): void {
    it('returns true for guests', function (): void {
        expect($this->policy->viewAny(null))->toBeTrue();
    });

    it('returns true for authenticated users', function (): void {
        expect($this->policy->viewAny($this->user))->toBeTrue();
    });
});

describe('view', function (): void {
    it('returns true for published mods with visible versions for guests', function (): void {
        $mod = Mod::factory()->create();
        ModVersion::factory()->for($mod)->create(['spt_version_constraint' => '', 'disabled' => false]);

        expect($this->policy->view(null, $mod))->toBeTrue();
    });

    it('returns false for disabled mods for guests', function (): void {
        $mod = Mod::factory()->disabled()->create();

        expect($this->policy->view(null, $mod))->toBeFalse();
    });

    it('returns false for disabled mods for regular users', function (): void {
        $mod = Mod::factory()->disabled()->create();

        expect($this->policy->view($this->user, $mod))->toBeFalse();
    });

    it('returns true for disabled mods for moderators', function (): void {
        $mod = Mod::factory()->disabled()->create();

        expect($this->policy->view($this->moderator, $mod))->toBeTrue();
    });

    it('returns true for disabled mods for admins', function (): void {
        $mod = Mod::factory()->disabled()->create();

        expect($this->policy->view($this->admin, $mod))->toBeTrue();
    });

    it('returns false for unpublished mods for guests', function (): void {
        $mod = Mod::factory()->unpublished()->create();

        expect($this->policy->view(null, $mod))->toBeFalse();
    });

    it('returns false for unpublished mods for regular users', function (): void {
        $mod = Mod::factory()->unpublished()->create();

        expect($this->policy->view($this->user, $mod))->toBeFalse();
    });

    it('returns true for unpublished mods for the owner', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->unpublished()->create(['owner_id' => $owner->id]);

        expect($this->policy->view($owner, $mod))->toBeTrue();
    });

    it('shows an unpublished mod to every member, whatever their boxes, but not to a pending invitee', function (): void {
        $mod = Mod::factory()->unpublished()->create();

        expect(rolesAllowed(collaboratorRoles($mod, CollaboratorPermission::PinComments), 'view', $mod))->toBe([
            'owner' => true, 'holder' => true, 'member' => true, 'invitee' => false,
            'stranger' => false, 'moderator' => true, 'admin' => true,
        ]);
    });

    it('returns true for unpublished mods for moderators', function (): void {
        $mod = Mod::factory()->unpublished()->create();

        expect($this->policy->view($this->moderator, $mod))->toBeTrue();
    });
});

describe('create', function (): void {
    it('allows when user has MFA enabled', function (): void {
        $mfaUser = User::factory()->withMfa()->create();

        $result = $this->policy->create($mfaUser);

        expect($result)->toBeInstanceOf(Response::class)
            ->and($result->allowed())->toBeTrue();
    });

    it('denies when user does not have MFA enabled', function (): void {
        $result = $this->policy->create($this->user);

        expect($result)->toBeInstanceOf(Response::class)
            ->and($result->denied())->toBeTrue();
    });
});

describe('update', function (): void {
    it('returns false for unverified users', function (): void {
        $unverified = User::factory()->unverified()->create();
        $mod = Mod::factory()->create();

        expect($this->policy->update($unverified, $mod))->toBeFalse();
    });

    it('returns true for moderators', function (): void {
        $mod = Mod::factory()->create();

        expect($this->policy->update($this->moderator, $mod))->toBeTrue();
    });

    it('returns true for admins', function (): void {
        $mod = Mod::factory()->create();

        expect($this->policy->update($this->admin, $mod))->toBeTrue();
    });

    it('returns true for the mod owner', function (): void {
        $mod = Mod::factory()->create(['owner_id' => $this->user->id]);

        expect($this->policy->update($this->user, $mod))->toBeTrue();
    });

    it('lets a member with EditDetails update the mod', function (): void {
        $mod = Mod::factory()->create();

        expect(rolesAllowed(collaboratorRoles($mod, CollaboratorPermission::EditDetails), 'update', $mod))->toBe([
            'owner' => true, 'holder' => true, 'member' => false, 'invitee' => false,
            'stranger' => false, 'moderator' => true, 'admin' => true,
        ]);
    });

    it('returns false for a regular user who is not the owner or author', function (): void {
        $mod = Mod::factory()->create();

        expect($this->policy->update($this->user, $mod))->toBeFalse();
    });
});

describe('delete', function (): void {
    it('returns false for unverified users', function (): void {
        $unverified = User::factory()->unverified()->create();
        $mod = Mod::factory()->create(['owner_id' => $unverified->id]);

        expect($this->policy->delete($unverified, $mod))->toBeFalse();
    });

    it('returns true for admins', function (): void {
        $mod = Mod::factory()->create();

        expect($this->policy->delete($this->admin, $mod))->toBeTrue();
    });

    it('returns true for the mod owner', function (): void {
        $mod = Mod::factory()->create(['owner_id' => $this->user->id]);

        expect($this->policy->delete($this->user, $mod))->toBeTrue();
    });

    it('returns false for a member holding every box', function (): void {
        $author = User::factory()->create();
        $mod = Mod::factory()->create();
        $mod->addCollaborator($author, CollaboratorPermission::applicableTo($mod));

        expect($this->policy->delete($author, $mod))->toBeFalse();
    });

    it('returns false for a regular user who is not the owner', function (): void {
        $mod = Mod::factory()->create();

        expect($this->policy->delete($this->user, $mod))->toBeFalse();
    });
});

describe('download', function (): void {
    it('returns true for published mods with visible versions for guests', function (): void {
        $mod = Mod::factory()->create();
        ModVersion::factory()->for($mod)->create(['spt_version_constraint' => '', 'disabled' => false]);

        expect($this->policy->download(null, $mod))->toBeTrue();
    });

    it('returns false for disabled mods for guests', function (): void {
        $mod = Mod::factory()->disabled()->create();

        expect($this->policy->download(null, $mod))->toBeFalse();
    });

    it('returns true for disabled mods for moderators', function (): void {
        $mod = Mod::factory()->disabled()->create();

        expect($this->policy->download($this->moderator, $mod))->toBeTrue();
    });
});

describe('forceDelete', function (): void {
    it('always returns false', function (): void {
        $mod = Mod::factory()->create();

        expect($this->policy->forceDelete($this->admin, $mod))->toBeFalse();
    });
});

describe('disable', function (): void {
    it('returns true for moderators', function (): void {
        $mod = Mod::factory()->create();

        expect($this->policy->disable($this->moderator, $mod))->toBeTrue();
    });

    it('returns true for admins', function (): void {
        $mod = Mod::factory()->create();

        expect($this->policy->disable($this->admin, $mod))->toBeTrue();
    });

    it('returns false for regular users', function (): void {
        $mod = Mod::factory()->create();

        expect($this->policy->disable($this->user, $mod))->toBeFalse();
    });

    it('returns false for unverified moderators', function (): void {
        $unverifiedMod = User::factory()->unverified()->moderator()->create();
        $mod = Mod::factory()->create();

        expect($this->policy->disable($unverifiedMod, $mod))->toBeFalse();
    });
});

describe('enable', function (): void {
    it('returns true for moderators', function (): void {
        $mod = Mod::factory()->create();

        expect($this->policy->enable($this->moderator, $mod))->toBeTrue();
    });

    it('returns true for admins', function (): void {
        $mod = Mod::factory()->create();

        expect($this->policy->enable($this->admin, $mod))->toBeTrue();
    });

    it('returns false for regular users', function (): void {
        $mod = Mod::factory()->create();

        expect($this->policy->enable($this->user, $mod))->toBeFalse();
    });
});

describe('unpublish', function (): void {
    it('returns true for the mod owner', function (): void {
        $mod = Mod::factory()->create(['owner_id' => $this->user->id]);

        expect($this->policy->unpublish($this->user, $mod))->toBeTrue();
    });

    it('lets a member with EditDetails unpublish the mod', function (): void {
        $mod = Mod::factory()->create();

        expect(rolesAllowed(collaboratorRoles($mod, CollaboratorPermission::EditDetails), 'unpublish', $mod))->toBe([
            'owner' => true, 'holder' => true, 'member' => false, 'invitee' => false,
            'stranger' => false, 'moderator' => false, 'admin' => false,
        ]);
    });

    it('returns false for a regular user who is not the owner or author', function (): void {
        $mod = Mod::factory()->create();

        expect($this->policy->unpublish($this->user, $mod))->toBeFalse();
    });

    it('returns false for unverified owners', function (): void {
        $unverified = User::factory()->unverified()->create();
        $mod = Mod::factory()->create(['owner_id' => $unverified->id]);

        expect($this->policy->unpublish($unverified, $mod))->toBeFalse();
    });
});

describe('publish', function (): void {
    it('returns true for the mod owner', function (): void {
        $mod = Mod::factory()->create(['owner_id' => $this->user->id]);

        expect($this->policy->publish($this->user, $mod))->toBeTrue();
    });

    it('lets a member with EditDetails publish the mod', function (): void {
        $mod = Mod::factory()->create();

        expect(rolesAllowed(collaboratorRoles($mod, CollaboratorPermission::EditDetails), 'publish', $mod))->toBe([
            'owner' => true, 'holder' => true, 'member' => false, 'invitee' => false,
            'stranger' => false, 'moderator' => false, 'admin' => false,
        ]);
    });

    it('returns false for a regular user who is not the owner or author', function (): void {
        $mod = Mod::factory()->create();

        expect($this->policy->publish($this->user, $mod))->toBeFalse();
    });

    it('returns false for unverified owners', function (): void {
        $unverified = User::factory()->unverified()->create();
        $mod = Mod::factory()->create(['owner_id' => $unverified->id]);

        expect($this->policy->publish($unverified, $mod))->toBeFalse();
    });
});

describe('feature', function (): void {
    it('returns true for admins', function (): void {
        $mod = Mod::factory()->create();

        expect($this->policy->feature($this->admin, $mod))->toBeTrue();
    });

    it('returns false for moderators', function (): void {
        $mod = Mod::factory()->create();

        expect($this->policy->feature($this->moderator, $mod))->toBeFalse();
    });

    it('returns false for regular users', function (): void {
        $mod = Mod::factory()->create();

        expect($this->policy->feature($this->user, $mod))->toBeFalse();
    });

    it('returns false for unverified admins', function (): void {
        $unverifiedAdmin = User::factory()->unverified()->admin()->create();
        $mod = Mod::factory()->create();

        expect($this->policy->feature($unverifiedAdmin, $mod))->toBeFalse();
    });
});

describe('unfeature', function (): void {
    it('returns true for admins', function (): void {
        $mod = Mod::factory()->create();

        expect($this->policy->unfeature($this->admin, $mod))->toBeTrue();
    });

    it('returns false for moderators', function (): void {
        $mod = Mod::factory()->create();

        expect($this->policy->unfeature($this->moderator, $mod))->toBeFalse();
    });

    it('returns false for regular users', function (): void {
        $mod = Mod::factory()->create();

        expect($this->policy->unfeature($this->user, $mod))->toBeFalse();
    });
});

describe('viewActions', function (): void {
    it('returns true for the mod owner', function (): void {
        $mod = Mod::factory()->create(['owner_id' => $this->user->id]);

        expect($this->policy->viewActions($this->user, $mod))->toBeTrue();
    });

    it('shows the menu to every member, whatever their boxes, but not to a pending invitee', function (): void {
        $mod = Mod::factory()->create();

        expect(rolesAllowed(collaboratorRoles($mod, CollaboratorPermission::ViewStats), 'viewActions', $mod))->toBe([
            'owner' => true, 'holder' => true, 'member' => true, 'invitee' => false,
            'stranger' => false, 'moderator' => false, 'admin' => false,
        ]);
    });

    it('returns false for a regular user who is not the owner or author', function (): void {
        $mod = Mod::factory()->create();

        expect($this->policy->viewActions($this->user, $mod))->toBeFalse();
    });

    it('returns false for moderators who are not the owner or author', function (): void {
        $mod = Mod::factory()->create();

        expect($this->policy->viewActions($this->moderator, $mod))->toBeFalse();
    });
});

describe('report', function (): void {
    it('returns true for a verified user who is not the owner or author', function (): void {
        $mod = Mod::factory()->create();

        expect($this->policy->report($this->user, $mod))->toBeTrue();
    });

    it('returns false for the mod owner', function (): void {
        $mod = Mod::factory()->create(['owner_id' => $this->user->id]);

        expect($this->policy->report($this->user, $mod))->toBeFalse();
    });

    it('returns false for a member holding a single unrelated box', function (): void {
        $author = User::factory()->create();
        $mod = Mod::factory()->create();
        $mod->addCollaborator($author, [CollaboratorPermission::PinComments]);

        expect($this->policy->report($author, $mod))->toBeFalse();
    });
});

describe('endorse', function (): void {
    it('allows a verified non-author whose account is old enough', function (): void {
        $user = User::factory()->create(['created_at' => now()->subDays(8)]);
        $mod = Mod::factory()->create();

        $result = $this->policy->endorse($user, $mod);

        expect($result)->toBeInstanceOf(Response::class)
            ->and($result->allowed())->toBeTrue();
    });

    it('denies the mod owner', function (): void {
        $user = User::factory()->create(['created_at' => now()->subDays(8)]);
        $mod = Mod::factory()->create(['owner_id' => $user->id]);

        $result = $this->policy->endorse($user, $mod);

        expect($result->denied())->toBeTrue()
            ->and($result->message())->toBe('You cannot endorse your own mod.');
    });

    it('denies a member holding a single unrelated box', function (): void {
        $author = User::factory()->create(['created_at' => now()->subDays(8)]);
        $mod = Mod::factory()->create();
        $mod->addCollaborator($author, [CollaboratorPermission::PinComments]);

        $result = $this->policy->endorse($author, $mod);

        expect($result->denied())->toBeTrue()
            ->and($result->message())->toBe('You cannot endorse your own mod.');
    });

    it('denies a user with an unverified email address', function (): void {
        $user = User::factory()->unverified()->create(['created_at' => now()->subDays(8)]);
        $mod = Mod::factory()->create();

        $result = $this->policy->endorse($user, $mod);

        expect($result->denied())->toBeTrue()
            ->and($result->message())->toBe('You must verify your email address before endorsing a mod.');
    });

    it('denies an account younger than seven days', function (): void {
        $user = User::factory()->create(['created_at' => now()->subDays(6)]);
        $mod = Mod::factory()->create();

        $result = $this->policy->endorse($user, $mod);

        expect($result->denied())->toBeTrue()
            ->and($result->message())->toBe('Your account must be at least 7 days old to endorse a mod.');
    });
});

describe('ignore', function (): void {
    it('allows a member to ignore a visible mod', function (): void {
        $mod = Mod::factory()->create();
        ModVersion::factory()->for($mod)->create(['spt_version_constraint' => '', 'disabled' => false]);

        expect($this->user->can('ignore', $mod))->toBeTrue();
    });

    it('denies the owner and members', function (): void {
        $mod = Mod::factory()->create();
        $author = User::factory()->create();
        $mod->addCollaborator($author, [CollaboratorPermission::PinComments]);

        expect($mod->owner->can('ignore', $mod))->toBeFalse()
            ->and($author->can('ignore', $mod))->toBeFalse();
    });
});

describe('own mod', function (): void {
    it('treats every member, but not a pending invitee, as the mod\'s own team', function (string $ability, bool $staff): void {
        $mod = modWithIssues();
        $roles = collaboratorRoles($mod, CollaboratorPermission::PinComments);
        $this->travel(8)->days();

        expect(rolesAllowed($roles, $ability, $mod))->toBe([
            'owner' => false, 'holder' => false, 'member' => false, 'invitee' => true,
            'stranger' => true, 'moderator' => $staff, 'admin' => $staff,
        ]);
    })->with([
        'endorse' => ['endorse', true],
        'react' => ['react', true],
        'subscribe' => ['subscribe', true],
        'ignore' => ['ignore', true],
        'report' => ['report', false],
    ]);
});
