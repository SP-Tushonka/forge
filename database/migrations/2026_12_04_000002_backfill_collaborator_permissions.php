<?php

declare(strict_types=1);

use App\Models\Addon;
use App\Models\Mod;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const array TYPES = [
        Mod::class => [
            'edit_details', 'manage_versions', 'manage_addons', 'view_stats', 'pin_comments',
            'moderate_comments', 'ban_from_comments', 'triage_issues', 'lock_issues', 'delete_issues', 'moderate_issue_threads',
            'ban_from_issues', 'manage_collaborators',
        ],
        Addon::class => [
            'edit_details', 'manage_versions', 'pin_comments', 'moderate_comments',
            'ban_from_comments', 'manage_collaborators',
        ],
    ];

    public function up(): void
    {
        foreach (self::TYPES as $type => $permissions) {
            $ids = DB::table('collaborators')
                ->where('authorable_type', $type)
                ->whereNotExists(fn (Builder $q): Builder => $q->select(DB::raw(1))
                    ->from('collaborator_permissions')
                    ->whereColumn('collaborator_permissions.collaborator_id', 'collaborators.id'))
                ->pluck('id');

            foreach ($ids->chunk(200) as $chunk) {
                $rows = [];

                foreach ($chunk as $id) {
                    foreach ($permissions as $permission) {
                        $rows[] = ['collaborator_id' => $id, 'permission' => $permission];
                    }
                }

                DB::table('collaborator_permissions')->insert($rows);
            }
        }
    }

    public function down(): void {}
};
