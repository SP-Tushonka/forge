<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('publishing_blocks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 10);
            $table->foreignId('blocked_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 1000);
            $table->timestamps();

            $table->unique(['user_id', 'kind']);
        });

        Schema::table('mods', function (Blueprint $table): void {
            $table->timestamp('pre_block_published_at')->nullable()->after('published_at');
        });

        Schema::table('addons', function (Blueprint $table): void {
            $table->timestamp('pre_block_published_at')->nullable()->after('published_at');
        });
    }

    public function down(): void
    {
        Schema::table('addons', function (Blueprint $table): void {
            $table->dropColumn('pre_block_published_at');
        });

        Schema::table('mods', function (Blueprint $table): void {
            $table->dropColumn('pre_block_published_at');
        });

        Schema::dropIfExists('publishing_blocks');
    }
};
