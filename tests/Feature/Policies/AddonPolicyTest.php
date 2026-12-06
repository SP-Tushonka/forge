<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Models\Addon;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\SptVersion;
use App\Models\User;
use App\Policies\AddonPolicy;

describe('view', function (): void {
    it('allows owner to view unpublished addon', function (): void {
        $owner = User::factory()->create();
        $addon = Addon::factory()->for($owner, 'owner')->create([
            'published_at' => null,
        ]);

        $this->actingAs($owner);

        expect($owner->can('view', $addon))->toBeTrue();
    });

    it('shows an unpublished addon to every member, whatever their boxes, but not to a pending invitee', function (): void {
        $addon = Addon::factory()->create(['published_at' => null]);

        expect(rolesAllowed(collaboratorRoles($addon, CollaboratorPermission::PinComments), 'view', $addon))->toBe([
            'owner' => true, 'holder' => true, 'member' => true, 'invitee' => false,
            'stranger' => false, 'moderator' => true, 'admin' => true,
        ]);
    });

    it('allows moderator to view unpublished addon', function (): void {
        $moderator = User::factory()->moderator()->create();
        $addon = Addon::factory()->create(['published_at' => null]);

        $this->actingAs($moderator);

        expect($moderator->can('view', $addon))->toBeTrue();
    });

    it('allows admin to view unpublished addon', function (): void {
        $admin = User::factory()->admin()->create();
        $addon = Addon::factory()->create(['published_at' => null]);

        $this->actingAs($admin);

        expect($admin->can('view', $addon))->toBeTrue();
    });

    it('prevents guest from viewing unpublished addon', function (): void {
        $addon = Addon::factory()->create(['published_at' => null]);

        $this->assertGuest();

        // No user is logged in here, so the policy is exercised directly with a null user.
        $policy = new AddonPolicy();
        $result = $policy->view(null, $addon);

        expect($result)->toBeFalse();
    });

    it('prevents owner from viewing disabled addon unless mod/admin', function (): void {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $addon = Addon::factory()->for($owner, 'owner')->published()->create([
            'disabled' => true,
        ]);

        $this->actingAs($owner);

        // Regular owners cannot view disabled addons per the policy.
        expect($owner->can('view', $addon))->toBeFalse();
    });

    describe('with an unpublished parent mod', function (): void {
        beforeEach(function (): void {
            $this->owner = User::factory()->create();
            $this->stranger = User::factory()->create();
            $this->mod = Mod::factory()->create(['published_at' => null]);
            $this->addon = Addon::factory()->for($this->mod)->for($this->owner, 'owner')->published()->withVersions(1)->create();
        });

        it('hides the addon from a guest and a stranger', function (): void {
            $policy = new AddonPolicy();

            expect($policy->view(null, $this->addon))->toBeFalse()
                ->and($this->stranger->can('view', $this->addon))->toBeFalse();
        });

        it('hides the addon when the parent is scheduled for the future', function (): void {
            $this->mod->update(['published_at' => now()->addWeek()]);

            expect((new AddonPolicy())->view(null, $this->addon->fresh()))->toBeFalse()
                ->and($this->stranger->can('view', $this->addon->fresh()))->toBeFalse();
        });

        it('still lets the addon owner and a moderator view it', function (): void {
            $moderator = User::factory()->moderator()->create();

            expect($this->owner->can('view', $this->addon))->toBeTrue()
                ->and($moderator->can('view', $this->addon))->toBeTrue();
        });
    });
});

describe('create', function (): void {
    it('requires MFA to create addon', function (): void {
        $userWithoutMfa = User::factory()->create();
        $mod = Mod::factory()->create();

        $this->actingAs($userWithoutMfa);

        expect($userWithoutMfa->can('create', [Addon::class, $mod]))->toBeFalse();
    });

    it('allows any user with MFA to create addon', function (): void {
        $user = User::factory()->withMfa()->create();
        $mod = Mod::factory()->create();

        $this->actingAs($user);

        expect($user->can('create', [Addon::class, $mod]))->toBeTrue();
    });

    it('prevents creating addon when mod has addons disabled', function (): void {
        $user = User::factory()->withMfa()->create();
        $mod = Mod::factory()->create([
            'addons_disabled' => true,
        ]);

        $this->actingAs($user);

        expect($user->can('create', [Addon::class, $mod]))->toBeFalse();
    });
});

describe('update', function (): void {
    it('allows owner to update addon', function (): void {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $addon = Addon::factory()->for($owner, 'owner')->create();

        $this->actingAs($owner);

        expect($owner->can('update', $addon))->toBeTrue();
    });

    it('lets a member with EditDetails update the addon', function (): void {
        $addon = Addon::factory()->create();

        expect(rolesAllowed(collaboratorRoles($addon, CollaboratorPermission::EditDetails), 'update', $addon))->toBe([
            'owner' => true, 'holder' => true, 'member' => false, 'invitee' => false,
            'stranger' => false, 'moderator' => true, 'admin' => true,
        ]);
    });

    it('allows admin to update addon', function (): void {
        $admin = User::factory()->admin()->create(['email_verified_at' => now()]);
        $addon = Addon::factory()->create();

        $this->actingAs($admin);

        expect($admin->can('update', $addon))->toBeTrue();
    });

    it('allows moderator to update addon', function (): void {
        $moderator = User::factory()->moderator()->create(['email_verified_at' => now()]);
        $addon = Addon::factory()->create();

        $this->actingAs($moderator);

        expect($moderator->can('update', $addon))->toBeTrue();
    });

    it('prevents non-author from updating addon', function (): void {
        $user = User::factory()->create();
        $addon = Addon::factory()->create();

        $this->actingAs($user);

        expect($user->can('update', $addon))->toBeFalse();
    });
});

describe('delete', function (): void {
    it('allows owner to delete addon', function (): void {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $addon = Addon::factory()->for($owner, 'owner')->create();

        $this->actingAs($owner);

        expect($owner->can('delete', $addon))->toBeTrue();
    });

    it('allows admin to delete addon', function (): void {
        $admin = User::factory()->admin()->create(['email_verified_at' => now()]);
        $addon = Addon::factory()->create();

        $this->actingAs($admin);

        expect($admin->can('delete', $addon))->toBeTrue();
    });

    it('prevents a member holding every box from deleting addon', function (): void {
        $author = User::factory()->create();
        $addon = Addon::factory()->create();
        $addon->addCollaborator($author, CollaboratorPermission::applicableTo($addon));

        $this->actingAs($author);

        expect($author->can('delete', $addon))->toBeFalse();
    });

    it('prevents moderator from deleting addon', function (): void {
        $moderator = User::factory()->moderator()->create();
        $addon = Addon::factory()->create();

        $this->actingAs($moderator);

        expect($moderator->can('delete', $addon))->toBeFalse();
    });
});

describe('publish', function (): void {
    it('allows owner with verified email to publish', function (): void {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $addon = Addon::factory()->for($owner, 'owner')->create(['published_at' => null]);

        $this->actingAs($owner);

        expect($owner->can('publish', $addon))->toBeTrue();
    });

    it('lets a member with EditDetails publish and unpublish the addon', function (string $ability): void {
        $addon = Addon::factory()->create(['published_at' => null]);

        expect(rolesAllowed(collaboratorRoles($addon, CollaboratorPermission::EditDetails), $ability, $addon))->toBe([
            'owner' => true, 'holder' => true, 'member' => false, 'invitee' => false,
            'stranger' => false, 'moderator' => false, 'admin' => false,
        ]);
    })->with(['publish', 'unpublish']);

    it('prevents user without verified email from publishing', function (): void {
        $owner = User::factory()->create(['email_verified_at' => null]);
        $addon = Addon::factory()->for($owner, 'owner')->create(['published_at' => null]);

        $this->actingAs($owner);

        expect($owner->can('publish', $addon))->toBeFalse();
    });

    it('prevents non-author from publishing', function (): void {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $addon = Addon::factory()->create(['published_at' => null]);

        $this->actingAs($user);

        expect($user->can('publish', $addon))->toBeFalse();
    });

    it('prevents publishing addon when parent mod is unpublished', function (): void {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $mod = Mod::factory()->unpublished()->create();
        $addon = Addon::factory()->for($mod)->for($owner, 'owner')->create(['published_at' => null]);

        $this->actingAs($owner);

        expect($owner->can('publish', $addon))->toBeFalse();
    });

    it('prevents publishing addon when parent mod has future publish date', function (): void {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $mod = Mod::factory()->create(['published_at' => now()->addDays(7)]);
        $addon = Addon::factory()->for($mod)->for($owner, 'owner')->create(['published_at' => null]);

        $this->actingAs($owner);

        expect($owner->can('publish', $addon))->toBeFalse();
    });
});

describe('disable', function (): void {
    it('allows moderator to disable addon', function (): void {
        $moderator = User::factory()->moderator()->create(['email_verified_at' => now()]);
        $addon = Addon::factory()->published()->create();

        $this->actingAs($moderator);

        expect($moderator->can('disable', $addon))->toBeTrue();
    });

    it('allows admin to disable addon', function (): void {
        $admin = User::factory()->admin()->create(['email_verified_at' => now()]);
        $addon = Addon::factory()->published()->create();

        $this->actingAs($admin);

        expect($admin->can('disable', $addon))->toBeTrue();
    });

    it('prevents regular user from disabling addon', function (): void {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $addon = Addon::factory()->published()->create();

        $this->actingAs($user);

        expect($user->can('disable', $addon))->toBeFalse();
    });

    it('prevents owner from disabling addon', function (): void {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $addon = Addon::factory()->for($owner, 'owner')->published()->create();

        $this->actingAs($owner);

        expect($owner->can('disable', $addon))->toBeFalse();
    });

    it('prevents moderator without verified email from disabling', function (): void {
        $moderator = User::factory()->moderator()->create(['email_verified_at' => null]);
        $addon = Addon::factory()->published()->create();

        $this->actingAs($moderator);

        expect($moderator->can('disable', $addon))->toBeFalse();
    });
});

describe('detach', function (): void {
    it('allows mod owner to detach addon', function (): void {
        $modOwner = User::factory()->create(['email_verified_at' => now()]);
        $mod = Mod::factory()->for($modOwner, 'owner')->create();
        $addon = Addon::factory()->for($mod)->create();

        $this->actingAs($modOwner);

        expect($modOwner->can('detach', $addon))->toBeTrue();
    });

    it('lets a member with ManageAddons on the parent mod detach the addon', function (): void {
        $mod = Mod::factory()->create();
        $addon = Addon::factory()->for($mod)->create();

        expect(rolesAllowed(collaboratorRoles($mod, CollaboratorPermission::ManageAddons), 'detach', $addon))->toBe([
            'owner' => true, 'holder' => true, 'member' => false, 'invitee' => false,
            'stranger' => false, 'moderator' => true, 'admin' => true,
        ]);
    });

    it('does not let an addon member who is not on the parent mod detach the addon', function (): void {
        $addon = Addon::factory()->create();
        $addonMember = User::factory()->create();
        $addon->addCollaborator($addonMember, CollaboratorPermission::applicableTo($addon));

        expect($addonMember->can('detach', $addon))->toBeFalse();
    });

    it('allows admin to detach addon', function (): void {
        $admin = User::factory()->admin()->create(['email_verified_at' => now()]);
        $mod = Mod::factory()->create();
        $addon = Addon::factory()->for($mod)->create();

        $this->actingAs($admin);

        expect($admin->can('detach', $addon))->toBeTrue();
    });

    it('prevents addon owner from detaching if not mod owner/author', function (): void {
        $addonOwner = User::factory()->create();
        $mod = Mod::factory()->create();
        $addon = Addon::factory()->for($mod)->for($addonOwner, 'owner')->create();

        $this->actingAs($addonOwner);

        expect($addonOwner->can('detach', $addon))->toBeFalse();
    });

    it('prevents detaching already detached addon', function (): void {
        $modOwner = User::factory()->create();
        $mod = Mod::factory()->for($modOwner, 'owner')->create();
        $addon = Addon::factory()->for($mod)->detached()->create();

        $this->actingAs($modOwner);

        expect($modOwner->can('detach', $addon))->toBeFalse();
    });

    it('prevents detaching addon without parent mod', function (): void {
        $user = User::factory()->admin()->create();
        $addon = Addon::factory()->create(['mod_id' => null]);

        $this->actingAs($user);

        expect($user->can('detach', $addon))->toBeFalse();
    });
});

describe('attach', function (): void {
    it('lets a member with ManageAddons on the parent mod attach the addon', function (): void {
        $mod = Mod::factory()->create();
        $addon = Addon::factory()->for($mod)->detached()->create();

        expect(rolesAllowed(collaboratorRoles($mod, CollaboratorPermission::ManageAddons), 'attach', $addon))->toBe([
            'owner' => true, 'holder' => true, 'member' => false, 'invitee' => false,
            'stranger' => false, 'moderator' => true, 'admin' => true,
        ]);
    });
});

describe('viewActions', function (): void {
    it('shows the menu to every member, whatever their boxes, but not to a pending invitee', function (): void {
        $addon = Addon::factory()->create();

        expect(rolesAllowed(collaboratorRoles($addon, CollaboratorPermission::PinComments), 'viewActions', $addon))->toBe([
            'owner' => true, 'holder' => true, 'member' => true, 'invitee' => false,
            'stranger' => false, 'moderator' => false, 'admin' => false,
        ]);
    });
});

describe('report', function (): void {
    it('allows a verified user who is not the owner or author to report an addon', function (): void {
        $user = User::factory()->create();
        $addon = Addon::factory()->create();

        expect($user->can('report', $addon))->toBeTrue();
    });

    it('prevents the addon owner from reporting their own addon', function (): void {
        $owner = User::factory()->create();
        $addon = Addon::factory()->for($owner, 'owner')->create();

        expect($owner->can('report', $addon))->toBeFalse();
    });

    it('prevents a member holding a single unrelated box from reporting the addon', function (): void {
        $author = User::factory()->create();
        $addon = Addon::factory()->create();
        $addon->addCollaborator($author, [CollaboratorPermission::PinComments]);

        expect($author->can('report', $addon))->toBeFalse();
    });
});

describe('endorse', function (): void {
    it('allows a verified stranger whose account is old enough', function (): void {
        $user = User::factory()->create(['created_at' => now()->subDays(8)]);
        $addon = Addon::factory()->create();

        expect((new AddonPolicy)->endorse($user, $addon)->allowed())->toBeTrue();
    });

    it('allows the owner of the parent mod', function (): void {
        $modOwner = User::factory()->create(['created_at' => now()->subDays(8)]);
        $mod = Mod::factory()->create(['owner_id' => $modOwner->id]);
        $addon = Addon::factory()->create(['mod_id' => $mod->id]);

        expect((new AddonPolicy)->endorse($modOwner, $addon)->allowed())->toBeTrue();
    });

    it('denies an unverified email address', function (): void {
        $user = User::factory()->unverified()->create(['created_at' => now()->subDays(8)]);
        $addon = Addon::factory()->create();

        $result = (new AddonPolicy)->endorse($user, $addon);

        expect($result->denied())->toBeTrue()
            ->and($result->message())->toBe('You must verify your email address before endorsing an addon.');
    });

    it('denies the addon owner', function (): void {
        $user = User::factory()->create(['created_at' => now()->subDays(8)]);
        $addon = Addon::factory()->for($user, 'owner')->create();

        $result = (new AddonPolicy)->endorse($user, $addon);

        expect($result->denied())->toBeTrue()
            ->and($result->message())->toBe('You cannot endorse your own addon.');
    });

    it('denies a member holding a single unrelated box', function (): void {
        $author = User::factory()->create(['created_at' => now()->subDays(8)]);
        $addon = Addon::factory()->create();
        $addon->addCollaborator($author, [CollaboratorPermission::PinComments]);

        $result = (new AddonPolicy)->endorse($author, $addon);

        expect($result->denied())->toBeTrue()
            ->and($result->message())->toBe('You cannot endorse your own addon.');
    });

    it('denies an account younger than seven days', function (): void {
        $user = User::factory()->create(['created_at' => now()->subDays(6)]);
        $addon = Addon::factory()->create();

        $result = (new AddonPolicy)->endorse($user, $addon);

        expect($result->denied())->toBeTrue()
            ->and($result->message())->toBe('Your account must be at least 7 days old to endorse an addon.');
    });
});

function viewableAddon(array $modAttributes = []): Addon
{
    $mod = Mod::factory()->create(['disabled' => false, 'published_at' => now()->subHour(), ...$modAttributes]);

    // A matching constraint survives the pivot re-resolution that any later SptVersion triggers.
    $sptVersion = SptVersion::factory()->create();
    ModVersion::factory()->for($mod)->create([
        'disabled' => false,
        'published_at' => now()->subHour(),
        'spt_version_constraint' => $sptVersion->version,
    ]);

    return Addon::factory()
        ->hasVersions(1, ['published_at' => now()->subHour(), 'disabled' => false])
        ->create(['mod_id' => $mod->id, 'disabled' => false, 'published_at' => now()->subHour()]);
}

describe('react', function (): void {
    it('allows a verified account regardless of age', function (): void {
        $user = User::factory()->create(['created_at' => now()->subDay()]);
        $addon = viewableAddon();

        expect((new AddonPolicy)->react($user, $addon)->allowed())->toBeTrue();
    });

    it('hides an addon whose parent mod is unpublished', function (): void {
        $user = User::factory()->create();
        $addon = viewableAddon(['published_at' => null]);

        $result = (new AddonPolicy)->react($user, $addon);

        expect($result->denied())->toBeTrue()
            ->and($result->status())->toBe(404);
    });

    it('hides an addon whose parent mod is disabled', function (): void {
        $user = User::factory()->create();
        $addon = viewableAddon(['disabled' => true]);

        $result = (new AddonPolicy)->react($user, $addon);

        expect($result->denied())->toBeTrue()
            ->and($result->status())->toBe(404);
    });

    it('denies an unverified email address', function (): void {
        $user = User::factory()->unverified()->create();
        $addon = viewableAddon();

        $result = (new AddonPolicy)->react($user, $addon);

        expect($result->denied())->toBeTrue()
            ->and($result->message())->toBe('You must verify your email address before reacting.');
    });

    it('denies the addon owner', function (): void {
        $user = User::factory()->create();
        $addon = Addon::factory()->for($user, 'owner')->create();

        $result = (new AddonPolicy)->react($user, $addon);

        expect($result->denied())->toBeTrue()
            ->and($result->message())->toBe('You cannot react to your own addon.');
    });

    it('denies a member holding a single unrelated box', function (): void {
        $author = User::factory()->create();
        $addon = Addon::factory()->create();
        $addon->addCollaborator($author, [CollaboratorPermission::PinComments]);

        $result = (new AddonPolicy)->react($author, $addon);

        expect($result->denied())->toBeTrue()
            ->and($result->message())->toBe('You cannot react to your own addon.');
    });
});

describe('own addon', function (): void {
    it('treats every member, but not a pending invitee, as the addon\'s own team', function (string $ability, bool $staff): void {
        $addon = viewableAddon();
        $roles = collaboratorRoles($addon, CollaboratorPermission::PinComments);
        $this->travel(8)->days();

        expect(rolesAllowed($roles, $ability, $addon))->toBe([
            'owner' => false, 'holder' => false, 'member' => false, 'invitee' => true,
            'stranger' => true, 'moderator' => $staff, 'admin' => $staff,
        ]);
    })->with([
        'endorse' => ['endorse', true],
        'react' => ['react', true],
        'report' => ['report', false],
    ]);
});
