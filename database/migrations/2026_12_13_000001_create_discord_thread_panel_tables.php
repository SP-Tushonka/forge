<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('mod_discord_threads', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('mod_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('discord_thread_id')->index();
            $table->string('status', 16);
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('reason')->nullable();
            $table->timestamps();

            $table->index(['mod_id', 'status']);
            $table->index(['status', 'created_at']);
        });

        // The tables below are written only by the Discord bot, so they carry no foreign keys.
        Schema::create('discord_threads', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->string('name', 100);
            $table->unsignedBigInteger('owner_discord_id')->nullable();
            $table->boolean('has_starter_message')->default(false);
            $table->boolean('archived')->default(false);
            $table->boolean('locked')->default(false);
            $table->timestamp('backfilled_at')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('discord_messages', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->unsignedBigInteger('thread_id');
            $table->unsignedBigInteger('author_id')->index();
            $table->unsignedTinyInteger('type');
            $table->text('content');
            $table->json('mentions')->nullable();
            $table->json('attachments')->nullable();
            $table->json('embeds')->nullable();
            $table->json('reactions')->nullable();
            $table->unsignedBigInteger('reply_to_id')->nullable();
            $table->timestamp('edited_at', 3)->nullable();
            $table->timestamp('created_at', 3);
            $table->char('content_hash', 64);
            $table->unsignedInteger('version')->default(1);

            $table->index(['thread_id', 'id']);
        });

        Schema::create('discord_authors', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->string('display_name', 100);
            $table->string('avatar', 255)->nullable();
            $table->unsignedInteger('color')->nullable();
            $table->unsignedInteger('color_secondary')->nullable();
            $table->unsignedInteger('color_tertiary')->nullable();
            $table->string('role_icon', 255)->nullable();
            $table->string('role_icon_emoji', 32)->nullable();
            $table->string('role_icon_name', 100)->nullable();
            $table->boolean('is_bot')->default(false);
            $table->timestamp('updated_at');
        });

        Schema::create('discord_viewers', function (Blueprint $table): void {
            $table->unsignedBigInteger('discord_user_id')->primary();
            $table->timestamp('updated_at');
        });

        Schema::create('discord_bot_status', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->timestamp('beat_at')->nullable();
            $table->string('state', 16);
            $table->text('detail')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('discord_bot_status');
        Schema::dropIfExists('discord_viewers');
        Schema::dropIfExists('discord_authors');
        Schema::dropIfExists('discord_messages');
        Schema::dropIfExists('discord_threads');
        Schema::dropIfExists('mod_discord_threads');
    }
};
