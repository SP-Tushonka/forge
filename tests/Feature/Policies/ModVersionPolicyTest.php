<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\User;
use App\Policies\ModVersionPolicy;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();

    $this->user = User::factory()->create();
    $this->moderator = User::factory()->moderator()->create();
    $this->admin = User::factory()->admin()->create();
    $this->policy = new ModVersionPolicy;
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
    it('returns true for enabled versions for guests', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->view(null, $version))->toBeTrue();
    });

    it('returns false for disabled versions for guests', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->disabled()->for($mod)->create();

        expect($this->policy->view(null, $version))->toBeFalse();
    });

    it('returns false for disabled versions for regular users', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->disabled()->for($mod)->create();

        expect($this->policy->view($this->user, $version))->toBeFalse();
    });

    it("shows a version that isn't held to a signed-in stranger", function (): void {
        $version = ModVersion::factory()->for(Mod::factory()->create())->create();

        expect($this->policy->view($this->user, $version))->toBeTrue();
    });

    it('shows a held version to its team and staff only', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->for($mod)->create();
        $version->updateQuietly(['held_at' => now()]);

        expect($this->policy->view(null, $version))->toBeFalse()
            ->and(rolesAllowed(collaboratorRoles($mod, CollaboratorPermission::ManageVersions), 'view', $version))->toBe([
                'owner' => true, 'holder' => true, 'member' => true, 'invitee' => false,
                'stranger' => false, 'moderator' => true, 'admin' => true,
            ]);
    });

    it('returns true for disabled versions for moderators', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->disabled()->for($mod)->create();

        expect($this->policy->view($this->moderator, $version))->toBeTrue();
    });

    it('returns true for disabled versions for admins', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->disabled()->for($mod)->create();

        expect($this->policy->view($this->admin, $version))->toBeTrue();
    });
});

describe('create', function (): void {
    it('returns true for the mod owner with MFA enabled', function (): void {
        $owner = User::factory()->withMfa()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);

        expect($this->policy->create($owner, $mod))->toBeTrue();
    });

    it('returns false for the mod owner without MFA', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);

        expect($this->policy->create($owner, $mod))->toBeFalse();
    });

    it('lets a member with ManageVersions create a version', function (): void {
        $mod = Mod::factory()->for(User::factory()->withMfa(), 'owner')->create();

        expect(rolesAllowed(collaboratorRoles($mod, CollaboratorPermission::ManageVersions), 'create', [ModVersion::class, $mod]))->toBe([
            'owner' => true, 'holder' => true, 'member' => false, 'invitee' => false,
            'stranger' => false, 'moderator' => false, 'admin' => false,
        ]);
    });

    it('still requires MFA from a member with ManageVersions', function (): void {
        $member = User::factory()->create();
        $mod = Mod::factory()->create();
        $mod->addCollaborator($member, [CollaboratorPermission::ManageVersions]);

        expect($this->policy->create($member, $mod))->toBeFalse();
    });

    it('returns false for a regular user with MFA enabled who is not the owner or author', function (): void {
        $mfaUser = User::factory()->withMfa()->create();
        $mod = Mod::factory()->create();

        expect($this->policy->create($mfaUser, $mod))->toBeFalse();
    });
});

describe('update', function (): void {
    it('returns false for unverified users', function (): void {
        $unverified = User::factory()->unverified()->create();
        $mod = Mod::factory()->create(['owner_id' => $unverified->id]);
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->update($unverified, $version))->toBeFalse();
    });

    it('returns true for moderators', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->update($this->moderator, $version))->toBeTrue();
    });

    it('returns true for admins', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->update($this->admin, $version))->toBeTrue();
    });

    it('returns true for the mod owner', function (): void {
        $mod = Mod::factory()->create(['owner_id' => $this->user->id]);
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->update($this->user, $version))->toBeTrue();
    });

    it('lets a member with ManageVersions update a version', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->for($mod)->create();

        expect(rolesAllowed(collaboratorRoles($mod, CollaboratorPermission::ManageVersions), 'update', $version))->toBe([
            'owner' => true, 'holder' => true, 'member' => false, 'invitee' => false,
            'stranger' => false, 'moderator' => true, 'admin' => true,
        ]);
    });

    it('returns false for a regular user who is not the owner or author', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->update($this->user, $version))->toBeFalse();
    });
});

describe('delete', function (): void {
    it('returns false for unverified users', function (): void {
        $unverified = User::factory()->unverified()->create();
        $mod = Mod::factory()->create(['owner_id' => $unverified->id]);
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->delete($unverified, $version))->toBeFalse();
    });

    it('returns true for admins', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->delete($this->admin, $version))->toBeTrue();
    });

    it('returns true for the mod owner', function (): void {
        $mod = Mod::factory()->create(['owner_id' => $this->user->id]);
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->delete($this->user, $version))->toBeTrue();
    });

    it('returns false for a member holding every box', function (): void {
        $author = User::factory()->create();
        $mod = Mod::factory()->create();
        $mod->addCollaborator($author, CollaboratorPermission::applicableTo($mod));

        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->delete($author, $version))->toBeFalse();
    });

    it('returns false for a regular user who is not the owner', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->delete($this->user, $version))->toBeFalse();
    });
});

describe('restore', function (): void {
    it('always returns false', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->restore($this->admin, $version))->toBeFalse();
    });
});

describe('forceDelete', function (): void {
    it('always returns false', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->forceDelete($this->admin, $version))->toBeFalse();
    });
});

describe('download', function (): void {
    it('returns true for moderators even when version is disabled', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->disabled()->for($mod)->create();

        expect($this->policy->download($this->moderator, $version))->toBeTrue();
    });

    it('returns true for the mod owner even when mod is unpublished', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->unpublished()->create(['owner_id' => $owner->id]);
        $version = ModVersion::factory()->for($mod)->create();
        $version->setRelation('mod', $mod);

        expect($this->policy->download($owner, $version))->toBeTrue();
    });

    it('lets every member, whatever their boxes, download from an unpublished mod, but not a pending invitee', function (): void {
        $mod = Mod::factory()->unpublished()->create();
        $version = ModVersion::factory()->for($mod)->create();
        $version->setRelation('mod', $mod);

        expect(rolesAllowed(collaboratorRoles($mod, CollaboratorPermission::PinComments), 'download', $version))->toBe([
            'owner' => true, 'holder' => true, 'member' => true, 'invitee' => false,
            'stranger' => false, 'moderator' => true, 'admin' => true,
        ]);
    });

    it('returns false for guests when the mod is unpublished', function (): void {
        $mod = Mod::factory()->unpublished()->create();
        $version = ModVersion::factory()->for($mod)->create();
        $version->setRelation('mod', $mod);

        expect($this->policy->download(null, $version))->toBeFalse();
    });

    it('returns false for guests when the mod is disabled', function (): void {
        $mod = Mod::factory()->disabled()->create();
        $version = ModVersion::factory()->for($mod)->create();
        $version->setRelation('mod', $mod);

        expect($this->policy->download(null, $version))->toBeFalse();
    });

    it('returns false for guests when the version is disabled', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->disabled()->for($mod)->create();
        $version->setRelation('mod', $mod);

        expect($this->policy->download(null, $version))->toBeFalse();
    });

    it('returns false for guests when the version itself is unpublished or scheduled', function (?string $publishedAt): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->for($mod)->create(['published_at' => $publishedAt ? now()->modify($publishedAt) : null]);
        $version->setRelation('mod', $mod);

        expect($this->policy->download(null, $version))->toBeFalse();
    })->with(['unpublished' => [null], 'scheduled' => ['+1 day']]);

    it('returns true for the mod owner when the version is scheduled', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->create(['owner_id' => $owner->id]);
        $version = ModVersion::factory()->for($mod)->create(['published_at' => now()->addDay()]);
        $version->setRelation('mod', $mod);

        expect($this->policy->download($owner, $version))->toBeTrue();
    });

    it('returns true for guests when everything is published and enabled', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->for($mod)->create();
        $version->setRelation('mod', $mod);

        expect($this->policy->download(null, $version))->toBeTrue();
    });
});

describe('disable', function (): void {
    it('returns true for moderators', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->disable($this->moderator, $version))->toBeTrue();
    });

    it('returns true for admins', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->disable($this->admin, $version))->toBeTrue();
    });

    it('returns false for regular users', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->disable($this->user, $version))->toBeFalse();
    });

    it('returns false for unverified moderators', function (): void {
        $unverifiedMod = User::factory()->unverified()->moderator()->create();
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->disable($unverifiedMod, $version))->toBeFalse();
    });
});

describe('enable', function (): void {
    it('returns true for moderators', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->enable($this->moderator, $version))->toBeTrue();
    });

    it('returns true for admins', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->enable($this->admin, $version))->toBeTrue();
    });

    it('returns false for regular users', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->enable($this->user, $version))->toBeFalse();
    });
});

describe('unpublish', function (): void {
    it('returns true for the mod owner', function (): void {
        $mod = Mod::factory()->create(['owner_id' => $this->user->id]);
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->unpublish($this->user, $version))->toBeTrue();
    });

    it('lets a member with ManageVersions unpublish a version', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->for($mod)->create();

        expect(rolesAllowed(collaboratorRoles($mod, CollaboratorPermission::ManageVersions), 'unpublish', $version))->toBe([
            'owner' => true, 'holder' => true, 'member' => false, 'invitee' => false,
            'stranger' => false, 'moderator' => false, 'admin' => false,
        ]);
    });

    it('returns false for a regular user who is not the owner or author', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->unpublish($this->user, $version))->toBeFalse();
    });

    it('returns false for unverified owners', function (): void {
        $unverified = User::factory()->unverified()->create();
        $mod = Mod::factory()->create(['owner_id' => $unverified->id]);
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->unpublish($unverified, $version))->toBeFalse();
    });
});

describe('publish', function (): void {
    it('returns true for the mod owner', function (): void {
        $mod = Mod::factory()->create(['owner_id' => $this->user->id]);
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->publish($this->user, $version))->toBeTrue();
    });

    it('lets a member with ManageVersions publish a version', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->for($mod)->create();

        expect(rolesAllowed(collaboratorRoles($mod, CollaboratorPermission::ManageVersions), 'publish', $version))->toBe([
            'owner' => true, 'holder' => true, 'member' => false, 'invitee' => false,
            'stranger' => false, 'moderator' => false, 'admin' => false,
        ]);
    });

    it('returns false for a regular user who is not the owner or author', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->publish($this->user, $version))->toBeFalse();
    });

    it('returns false for unverified owners', function (): void {
        $unverified = User::factory()->unverified()->create();
        $mod = Mod::factory()->create(['owner_id' => $unverified->id]);
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->publish($unverified, $version))->toBeFalse();
    });
});

describe('submitVerification', function (): void {
    it('returns false for unverified users', function (): void {
        $unverified = User::factory()->unverified()->create();
        $mod = Mod::factory()->create(['owner_id' => $unverified->id]);
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->submitVerification($unverified, $version))->toBeFalse();
    });

    it('returns true for the mod owner', function (): void {
        $mod = Mod::factory()->create(['owner_id' => $this->user->id]);
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->submitVerification($this->user, $version))->toBeTrue();
    });

    it('lets a member with ManageVersions submit a version for verification', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->for($mod)->create();

        expect(rolesAllowed(collaboratorRoles($mod, CollaboratorPermission::ManageVersions), 'submitVerification', $version))->toBe([
            'owner' => true, 'holder' => true, 'member' => false, 'invitee' => false,
            'stranger' => false, 'moderator' => true, 'admin' => true,
        ]);
    });

    it('returns true for moderators', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->submitVerification($this->moderator, $version))->toBeTrue();
    });

    it('returns true for admins', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->submitVerification($this->admin, $version))->toBeTrue();
    });

    it('returns false for a regular user who is not the owner or author', function (): void {
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->for($mod)->create();

        expect($this->policy->submitVerification($this->user, $version))->toBeFalse();
    });
});
