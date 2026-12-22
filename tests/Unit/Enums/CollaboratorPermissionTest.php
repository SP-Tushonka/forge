<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Models\Addon;
use App\Models\Mod;

it('applies 13 boxes to mods and 7 to addons', function (): void {
    expect(CollaboratorPermission::applicableTo(new Mod))->toHaveCount(13)
        ->and(array_map(fn (CollaboratorPermission $p) => $p->value, CollaboratorPermission::applicableTo(new Addon)))
        ->toBe(['edit_details', 'manage_versions', 'view_stats', 'pin_comments', 'moderate_comments', 'ban_from_comments', 'manage_collaborators']);
});

it('maintainer preset is everything applicable except manage collaborators', function (): void {
    expect(CollaboratorPermission::maintainerPreset(new Mod))->toHaveCount(12)->not->toContain(CollaboratorPermission::ManageCollaborators)
        ->and(CollaboratorPermission::maintainerPreset(new Addon))->toHaveCount(6);
});

it('gives every group one icon', function (): void {
    $icons = [];
    foreach (CollaboratorPermission::cases() as $permission) {
        $icons[$permission->group()][] = $permission->groupIcon();
    }

    expect(array_map(fn (array $names): array => array_values(array_unique($names)), $icons))->toBe([
        'Content' => ['document-text'],
        'Comments' => ['chat-bubble-left-ellipsis'],
        'Issues' => ['bug-ant'],
        'Team' => ['user-group'],
    ]);
});

it('collaborator preset is the two comment moderation boxes', function (): void {
    expect(CollaboratorPermission::collaboratorPreset())->toBe([CollaboratorPermission::PinComments, CollaboratorPermission::ModerateComments]);
});
