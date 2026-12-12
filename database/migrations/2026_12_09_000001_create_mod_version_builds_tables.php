<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mod_version_builds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('mod_version_id')->constrained()->cascadeOnDelete();
            $table->string('link')->default('');
            $table->unsignedBigInteger('content_length')->nullable();
            $table->string('etag')->nullable();
            $table->string('last_modified_header')->nullable();
            $table->string('spt_version_constraint', 75)->default('');
            $table->string('verification_status')->nullable();
            $table->timestamp('last_verified_at')->nullable();
            $table->unsignedBigInteger('downloads')->default(0);
            $table->boolean('disabled')->default(false);
            $table->timestamp('subscribers_notified_at')->nullable();
            $table->boolean('discord_notification_sent')->default(false);
            $table->timestamps();

            $table->index('mod_version_id');
        });

        Schema::create('mod_version_build_spt_version', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('mod_version_build_id')->constrained()->cascadeOnDelete();
            $table->foreignId('spt_version_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['mod_version_build_id', 'spt_version_id'], 'mod_version_build_spt_version_unique');
        });

        Schema::create('mod_spt_line_daily_downloads', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('mod_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->unsignedTinyInteger('spt_line'); // 0 = Legacy (a build with no SPT versions)
            $table->unsignedInteger('downloads');
            $table->timestamps();

            $table->unique(['mod_id', 'date', 'spt_line'], 'mod_spt_line_daily_downloads_unique');
        });

        Schema::table('verification_results', function (Blueprint $table): void {
            $table->foreignId('mod_version_build_id')->nullable()->constrained()->cascadeOnDelete();
        });

        Schema::table('mod_issues', function (Blueprint $table): void {
            $table->foreignId('affected_mod_version_build_id')->nullable()->constrained('mod_version_builds')->nullOnDelete();
            $table->unsignedTinyInteger('fixed_spt_line')->nullable();
        });

        Schema::table('mod_versions', function (Blueprint $table): void {
            $table->timestamp('latest_build_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mod_versions', function (Blueprint $table): void {
            $table->dropColumn('latest_build_at');
        });

        Schema::table('mod_issues', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('affected_mod_version_build_id');
            $table->dropColumn('fixed_spt_line');
        });

        Schema::table('verification_results', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('mod_version_build_id');
        });

        Schema::dropIfExists('mod_spt_line_daily_downloads');
        Schema::dropIfExists('mod_version_build_spt_version');
        Schema::dropIfExists('mod_version_builds');
    }
};
