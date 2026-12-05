<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const array TYPES = [
        'App\Models\Mod' => [
            'edit_details', 'upload_versions', 'edit_versions', 'manage_addons', 'view_stats', 'pin_comments',
            'moderate_comments', 'ban_from_comments', 'triage_issues', 'lock_issues', 'delete_issues', 'moderate_issue_threads',
            'ban_from_issues', 'manage_collaborators',
        ],
        'App\Models\Addon' => [
            'edit_details', 'upload_versions', 'edit_versions', 'pin_comments', 'moderate_comments',
            'ban_from_comments', 'manage_collaborators',
        ],
    ];

    public function up(): void
    {
        foreach (self::TYPES as $type => $permissions) {
            $ids = DB::table('collaborators')
                ->where('authorable_type', $type)
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))
                    ->from('collaborator_permissions')
                    ->whereColumn('collaborator_permissions.collaborator_id', 'collaborators.id'))
                ->pluck('id');

            foreach ($ids->chunk(200) as $chunk) {
                DB::table('collaborator_permissions')->insert(
                    $chunk->flatMap(fn (int|string $id): array => array_map(
                        fn (string $permission): array => ['collaborator_id' => (int) $id, 'permission' => $permission],
                        $permissions,
                    ))->all(),
                );
            }
        }
    }

    public function down(): void {}
};
