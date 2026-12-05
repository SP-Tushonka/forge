<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Models\Addon;
use App\Models\Mod;

it('applies 13 boxes to mods and 6 to addons', function (): void {
    expect(CollaboratorPermission::applicableTo(new Mod))->toHaveCount(13)
        ->and(array_map(fn ($p) => $p->value, CollaboratorPermission::applicableTo(new Addon)))
        ->toBe(['edit_details', 'manage_versions', 'pin_comments', 'moderate_comments', 'ban_from_comments', 'manage_collaborators']);
});

it('maintainer preset is everything applicable except manage collaborators', function (): void {
    expect(CollaboratorPermission::maintainerPreset(new Mod))->toHaveCount(12)->not->toContain(CollaboratorPermission::ManageCollaborators)
        ->and(CollaboratorPermission::maintainerPreset(new Addon))->toHaveCount(5);
});

it('collaborator preset is the two comment moderation boxes', function (): void {
    expect(CollaboratorPermission::collaboratorPreset())->toBe([CollaboratorPermission::PinComments, CollaboratorPermission::ModerateComments]);
});
