<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The "Updated" sort, homepage section, Recently Updated page and nav badge read latest_build_at the way they read
     * created_at through mod_versions_latest_version_sort_index.
     */
    public function up(): void
    {
        Schema::table('mod_versions', function (Blueprint $table): void {
            $table->index(
                ['mod_id', 'disabled', 'published_at', 'latest_build_at'],
                'mod_versions_latest_build_sort_index'
            );
        });
    }

    public function down(): void
    {
        Schema::table('mod_versions', function (Blueprint $table): void {
            $table->dropIndex('mod_versions_latest_build_sort_index');
        });
    }
};
