<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Models\Addon;
use App\Models\Collaborator;
use App\Models\Mod;

function runCollaboratorBackfill(): void
{
    (require database_path('migrations/2026_12_04_000002_backfill_collaborator_permissions.php'))->up();
}

it('grants existing mod collaborators every mod box', function (): void {
    $collaborator = Collaborator::factory()->for(Mod::factory(), 'authorable')->create();

    runCollaboratorBackfill();

    expect($collaborator->fresh()->permissions())->toEqualCanonicalizing(CollaboratorPermission::cases());
});

it('grants existing addon collaborators every addon box that existed then', function (): void {
    $collaborator = Collaborator::factory()->for(Addon::factory(), 'authorable')->create();

    runCollaboratorBackfill();

    expect($collaborator->fresh()->permissions())->toEqualCanonicalizing([
        CollaboratorPermission::EditDetails,
        CollaboratorPermission::ManageVersions,
        CollaboratorPermission::PinComments,
        CollaboratorPermission::ModerateComments,
        CollaboratorPermission::BanFromComments,
        CollaboratorPermission::ManageCollaborators,
    ]);
});

it('leaves collaborators that already have grants untouched', function (): void {
    $collaborator = Collaborator::factory()->for(Mod::factory(), 'authorable')
        ->withPermissions([CollaboratorPermission::PinComments])->create();

    runCollaboratorBackfill();

    expect($collaborator->fresh()->permissions())->toBe([CollaboratorPermission::PinComments]);
});
