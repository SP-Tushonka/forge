<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();
});

it('lets version managers with MFA add builds, never to legacy versions', function (): void {
    $mod = Mod::factory()->for(User::factory()->withMfa(), 'owner')->create();
    $version = ModVersion::factory()->for($mod)->create(['spt_version_constraint' => '~4.0.0']);
    $legacy = ModVersion::factory()->for($mod)->create(['version' => '0.0.1', 'spt_version_constraint' => '']);
    $roles = collaboratorRoles($mod, CollaboratorPermission::ManageVersions);

    expect(rolesAllowed($roles, 'create', [ModVersionBuild::class, $version]))->toBe([
        'owner' => true,
        'holder' => true,
        'member' => false,
        'invitee' => false,
        'stranger' => false,
        'moderator' => false,
        'admin' => false,
    ])
        ->and(array_filter(rolesAllowed($roles, 'create', [ModVersionBuild::class, $legacy])))->toBeEmpty();

    $noMfa = User::factory()->create();
    $mod->addCollaborator($noMfa, [CollaboratorPermission::ManageVersions]);

    expect(Gate::forUser($noMfa)->allows('create', [ModVersionBuild::class, $version]))->toBeFalse();
});

it('lets version managers edit builds', function (): void {
    $mod = Mod::factory()->create();
    $build = ModVersion::factory()->for($mod)->create()->builds()->firstOrFail();

    expect(rolesAllowed(collaboratorRoles($mod, CollaboratorPermission::ManageVersions), 'update', $build))->toBe([
        'owner' => true,
        'holder' => true,
        'member' => false,
        'invitee' => false,
        'stranger' => false,
        'moderator' => true,
        'admin' => true,
    ]);
});

it('only lets owners and admins remove a build, never the last one', function (): void {
    $mod = Mod::factory()->create();
    $version = ModVersion::factory()->for($mod)->create();
    $roles = collaboratorRoles($mod, CollaboratorPermission::ManageVersions);
    $only = $version->builds()->firstOrFail();

    expect(array_filter(rolesAllowed($roles, 'delete', $only)))->toBeEmpty();

    $second = ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => '~4.1.0']);

    expect(rolesAllowed($roles, 'delete', $second))->toBe([
        'owner' => true,
        'holder' => false,
        'member' => false,
        'invitee' => false,
        'stranger' => false,
        'moderator' => false,
        'admin' => true,
    ]);
});

it('only lets moderators and admins with verified email disable and enable builds', function (): void {
    $mod = Mod::factory()->create();
    $version = ModVersion::factory()->for($mod)->create();
    $enabled = $version->builds()->firstOrFail();
    $disabled = ModVersionBuild::factory()->for($version, 'modVersion')->disabled()->create(['spt_version_constraint' => '~4.1.0']);
    $roles = collaboratorRoles($mod, CollaboratorPermission::ManageVersions);

    $staffOnly = [
        'owner' => false,
        'holder' => false,
        'member' => false,
        'invitee' => false,
        'stranger' => false,
        'moderator' => true,
        'admin' => true,
    ];

    expect(rolesAllowed($roles, 'disable', $enabled))->toBe($staffOnly)
        ->and(array_filter(rolesAllowed($roles, 'disable', $disabled)))->toBeEmpty()
        ->and(rolesAllowed($roles, 'enable', $disabled))->toBe($staffOnly)
        ->and(array_filter(rolesAllowed($roles, 'enable', $enabled)))->toBeEmpty();

    $unverified = User::factory()->moderator()->unverified()->create();

    expect(Gate::forUser($unverified)->allows('disable', $enabled))->toBeFalse();
});

it('never allows downloading a disabled build', function (): void {
    $mod = Mod::factory()->create();
    $version = ModVersion::factory()->for($mod)->create();
    $enabled = $version->builds()->firstOrFail();
    $disabled = ModVersionBuild::factory()->for($version, 'modVersion')->disabled()->create(['spt_version_constraint' => '~4.1.0']);
    $admin = User::factory()->admin()->create();

    expect(Gate::forUser(null)->allows('download', $enabled))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('download', $disabled))->toBeFalse()
        ->and(Gate::forUser($mod->owner)->allows('download', $disabled))->toBeFalse();
});

it('lets version managers submit a build for verification', function (): void {
    $mod = Mod::factory()->create();
    $build = ModVersion::factory()->for($mod)->create()->builds()->firstOrFail();

    expect(rolesAllowed(collaboratorRoles($mod, CollaboratorPermission::ManageVersions), 'submitVerification', $build))->toBe([
        'owner' => true,
        'holder' => true,
        'member' => false,
        'invitee' => false,
        'stranger' => false,
        'moderator' => true,
        'admin' => true,
    ]);
});
