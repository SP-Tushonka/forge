<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Models\Addon;
use App\Models\Collaborator;
use App\Models\CollaboratorGrant;
use App\Models\CollaboratorInvitation;
use App\Models\Mod;
use App\Models\User;
use App\Services\ModeratorChatService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

describe('Mod', function (): void {
    it('treats the owner as holding every applicable box', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->for($owner, 'owner')->create();

        expect($mod->collaboratorCan($owner, CollaboratorPermission::BanFromIssues))->toBeTrue()
            ->and($mod->isCollaborator($owner))->toBeTrue();
    });

    it('grants a member only the boxes they hold', function (): void {
        $mod = Mod::factory()->create();
        $member = User::factory()->create();
        $mod->addCollaborator($member, [CollaboratorPermission::ManageVersions]);

        expect($mod->collaboratorCan($member, CollaboratorPermission::ManageVersions))->toBeTrue()
            ->and($mod->collaboratorCan($member, CollaboratorPermission::EditDetails))->toBeFalse()
            ->and($mod->isCollaborator($member))->toBeTrue()
            ->and($mod->collaborators->pluck('id')->all())->toBe([$member->id]);
    });

    it('uses the maintainer preset when no permissions are given', function (): void {
        $mod = Mod::factory()->create();
        $member = User::factory()->create();
        $mod->addCollaborator($member);

        expect($mod->collaboratorCan($member, CollaboratorPermission::EditDetails))->toBeTrue()
            ->and($mod->collaboratorCan($member, CollaboratorPermission::ManageCollaborators))->toBeFalse();
    });

    it('replaces the permissions when the member is added again', function (): void {
        $mod = Mod::factory()->create();
        $member = User::factory()->create();
        $mod->addCollaborator($member, [CollaboratorPermission::EditDetails, CollaboratorPermission::ViewStats]);
        $mod->addCollaborator($member, [CollaboratorPermission::ViewStats, CollaboratorPermission::PinComments]);

        $permissions = $mod->membershipFor($member)->permissions();

        expect(Collaborator::query()->count())->toBe(1)
            ->and($permissions)->toEqualCanonicalizing([CollaboratorPermission::ViewStats, CollaboratorPermission::PinComments]);
    });

    it('refuses to add the owner as a member', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->for($owner, 'owner')->create();

        $mod->addCollaborator($owner);
    })->throws(InvalidArgumentException::class);

    it('uses loaded relations without extra queries', function (): void {
        $mod = Mod::factory()->create();
        $member = User::factory()->create();
        $stranger = User::factory()->create();
        $mod->addCollaborator($member, [CollaboratorPermission::ViewStats]);
        $mod->load('memberships.grants');
        $member->load('publishingBlocks');

        DB::enableQueryLog();
        $result = [
            $mod->isCollaborator($member),
            $mod->isCollaborator($stranger),
            $mod->collaboratorCan($member, CollaboratorPermission::ViewStats),
            $mod->collaboratorCan($member, CollaboratorPermission::EditDetails),
        ];
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        expect($result)->toBe([true, false, true, false])->and($queries)->toBe(0);
    });

    it('lists the owner and the members holding a box', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->for($owner, 'owner')->create();
        $stats = User::factory()->create();
        $other = User::factory()->create();
        $mod->addCollaborator($stats, [CollaboratorPermission::ViewStats]);
        $mod->addCollaborator($other, [CollaboratorPermission::PinComments]);

        expect($mod->collaboratorsWith(CollaboratorPermission::ViewStats)->pluck('id')->sort()->values()->all())
            ->toBe(collect([$owner->id, $stats->id])->sort()->values()->all());
    });

    it('pending invitee is a stranger everywhere', function (): void {
        $mod = Mod::factory()->unpublished()->create();
        $invitee = User::factory()->create();
        CollaboratorInvitation::factory()->create([
            'authorable_type' => Mod::class,
            'authorable_id' => $mod->id,
            'user_id' => $invitee->id,
            'permissions' => CollaboratorPermission::applicableTo($mod),
        ]);

        $this->actingAs($invitee);

        expect($mod->isCollaborator($invitee))->toBeFalse()
            ->and($mod->collaboratorCan($invitee, CollaboratorPermission::EditDetails))->toBeFalse()
            ->and(Mod::query()->whereKey($mod->id)->exists())->toBeFalse()
            ->and($mod->collaborators->pluck('id'))->not->toContain($invitee->id)
            ->and(resolve(ModeratorChatService::class)->recipientsFor($mod)->pluck('id'))->not->toContain($invitee->id);
    });

    it('sees an unpublished mod right after being added, without waiting for the cache', function (): void {
        $mod = Mod::factory()->unpublished()->create();
        $member = User::factory()->create();
        $this->actingAs($member);

        expect(Mod::query()->whereKey($mod->id)->exists())->toBeFalse();

        $mod->addCollaborator($member);

        expect(Mod::query()->whereKey($mod->id)->exists())->toBeTrue();
    });

    it('resolves the authorable of a membership on an unpublished mod', function (): void {
        $mod = Mod::factory()->unpublished()->create();
        $member = User::factory()->create();
        $membership = $mod->addCollaborator($member);
        $invitation = CollaboratorInvitation::factory()->create([
            'authorable_type' => Mod::class,
            'authorable_id' => $mod->id,
        ]);

        $this->actingAs(User::factory()->create());

        expect($membership->fresh()->authorable?->is($mod))->toBeTrue()
            ->and($invitation->fresh()->authorable?->is($mod))->toBeTrue();
    });

    it('removes memberships, grants and invitations when the mod is deleted', function (): void {
        $mod = Mod::factory()->create();
        $mod->addCollaborator(User::factory()->create());
        CollaboratorInvitation::factory()->create([
            'authorable_type' => Mod::class,
            'authorable_id' => $mod->id,
        ]);

        $mod->delete();

        expect(Collaborator::query()->count())->toBe(0)
            ->and(CollaboratorGrant::query()->count())->toBe(0)
            ->and(CollaboratorInvitation::query()->count())->toBe(0);
    });

    it('flags staff moderation only when staff lack the box', function (): void {
        $owner = User::factory()->create();
        $mod = Mod::factory()->for($owner, 'owner')->create();
        $staff = User::factory()->moderator()->create();
        $staffMember = User::factory()->moderator()->create();
        $mod->addCollaborator($staffMember, [CollaboratorPermission::EditDetails]);

        expect($mod->staffModeration($staff, CollaboratorPermission::EditDetails))->toBeTrue()
            ->and($mod->staffModeration($staffMember, CollaboratorPermission::EditDetails))->toBeFalse()
            ->and($mod->staffModeration($staffMember, CollaboratorPermission::ViewStats))->toBeTrue()
            ->and($mod->staffModeration($staff, null))->toBeTrue()
            ->and($mod->staffModeration($owner, null))->toBeFalse()
            ->and($mod->staffModeration(User::factory()->create(), null))->toBeFalse();
    });

    it('forgets the authored caches', function (): void {
        $mod = Mod::factory()->create();
        $member = User::factory()->create();
        Cache::put(sprintf('user:%d:authored-mod-ids', $member->id), [999], 300);
        Cache::put(sprintf('user:%d:authored-addon-ids', $member->id), [999], 300);

        $mod->addCollaborator($member);

        expect(Cache::has(sprintf('user:%d:authored-mod-ids', $member->id)))->toBeFalse()
            ->and(Cache::has(sprintf('user:%d:authored-addon-ids', $member->id)))->toBeFalse();
    });

    it('splits members into maintainers and collaborators, each sorted by name', function (): void {
        $mod = Mod::factory()->create();
        $teams = [
            'zed' => [CollaboratorPermission::ManageVersions],
            'Amy' => [CollaboratorPermission::ManageVersions, CollaboratorPermission::ManageCollaborators],
            'Cat' => [CollaboratorPermission::PinComments],
            'bob' => [CollaboratorPermission::ManageCollaborators],
        ];
        foreach ($teams as $name => $boxes) {
            $mod->addCollaborator(User::factory()->create(['name' => $name]), $boxes);
        }

        [$maintainers, $collaborators] = $mod->fresh()->maintainersAndCollaborators();

        expect($maintainers->pluck('name')->all())->toBe(['Amy', 'zed'])
            ->and($collaborators->pluck('name')->all())->toBe(['bob', 'Cat'])
            ->and($maintainers->merge($collaborators)->pluck('id'))->not->toContain($mod->owner_id);
    });
});

describe('Addon', function (): void {
    it('treats the owner as holding every applicable box', function (): void {
        $owner = User::factory()->create();
        $addon = Addon::factory()->for($owner, 'owner')->create();

        expect($addon->collaboratorCan($owner, CollaboratorPermission::EditDetails))->toBeTrue()
            ->and($addon->isCollaborator($owner))->toBeTrue();
    });

    it('never grants an issue box on an addon', function (): void {
        $owner = User::factory()->create();
        $addon = Addon::factory()->for($owner, 'owner')->create();
        $member = User::factory()->create();
        $addon->addCollaborator($member, [CollaboratorPermission::TriageIssues, CollaboratorPermission::EditDetails]);

        expect($addon->collaboratorCan($owner, CollaboratorPermission::TriageIssues))->toBeFalse()
            ->and($addon->collaboratorCan($member, CollaboratorPermission::TriageIssues))->toBeFalse()
            ->and($addon->collaboratorCan($member, CollaboratorPermission::EditDetails))->toBeTrue();
    });

    it('grants a member only the boxes they hold', function (): void {
        $addon = Addon::factory()->create();
        $member = User::factory()->create();
        $addon->addCollaborator($member, [CollaboratorPermission::ManageVersions]);

        expect($addon->collaboratorCan($member, CollaboratorPermission::ManageVersions))->toBeTrue()
            ->and($addon->collaboratorCan($member, CollaboratorPermission::EditDetails))->toBeFalse();
    });

    it('uses only the applicable maintainer preset', function (): void {
        $addon = Addon::factory()->create();
        $member = User::factory()->create();
        $addon->addCollaborator($member);

        expect($addon->membershipFor($member)->permissions())->toEqualCanonicalizing(CollaboratorPermission::maintainerPreset($addon));
    });

    it('pending invitee is a stranger everywhere', function (): void {
        $addon = Addon::factory()->unpublished()->create();
        $invitee = User::factory()->create();
        CollaboratorInvitation::factory()->create([
            'authorable_type' => Addon::class,
            'authorable_id' => $addon->id,
            'user_id' => $invitee->id,
            'permissions' => CollaboratorPermission::applicableTo($addon),
        ]);

        $this->actingAs($invitee);

        expect($addon->isCollaborator($invitee))->toBeFalse()
            ->and($addon->collaboratorCan($invitee, CollaboratorPermission::EditDetails))->toBeFalse()
            ->and(Addon::query()->whereKey($addon->id)->exists())->toBeFalse();
    });

    it('sees an unpublished addon right after being added, without waiting for the cache', function (): void {
        $addon = Addon::factory()->unpublished()->create();
        $member = User::factory()->create();
        $this->actingAs($member);

        expect(Addon::query()->whereKey($addon->id)->exists())->toBeFalse();

        $addon->addCollaborator($member);

        expect(Addon::query()->whereKey($addon->id)->exists())->toBeTrue();
    });

    it('removes memberships, grants and invitations when the addon is deleted', function (): void {
        $addon = Addon::factory()->create();
        $addon->addCollaborator(User::factory()->create());
        CollaboratorInvitation::factory()->create([
            'authorable_type' => Addon::class,
            'authorable_id' => $addon->id,
        ]);

        $addon->delete();

        expect(Collaborator::query()->count())->toBe(0)
            ->and(CollaboratorGrant::query()->count())->toBe(0)
            ->and(CollaboratorInvitation::query()->count())->toBe(0);
    });

    it('flags staff moderation only when staff lack the box', function (): void {
        $addon = Addon::factory()->create();
        $staff = User::factory()->moderator()->create();
        $staffMember = User::factory()->moderator()->create();
        $addon->addCollaborator($staffMember, [CollaboratorPermission::EditDetails]);

        expect($addon->staffModeration($staff, CollaboratorPermission::EditDetails))->toBeTrue()
            ->and($addon->staffModeration($staffMember, CollaboratorPermission::EditDetails))->toBeFalse()
            ->and($addon->staffModeration($staff, null))->toBeTrue();
    });
});
