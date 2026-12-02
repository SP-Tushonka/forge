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
        Schema::table('conversations', function (Blueprint $table): void {
            $table->unsignedInteger('moderator_chat_number')->default(0)->after('user2_id');

            // MySQL needs an index covering the user foreign keys at all times, so the new unique goes in first.
            $table->unique(['user1_id', 'user2_id', 'moderator_chat_number']);
            $table->dropUnique(['user1_id', 'user2_id']);
        });

        Schema::table('messages', function (Blueprint $table): void {
            $table->foreignId('author_id')->nullable()->after('user_id')->constrained('users')->nullOnDelete();
            $table->foreignId('tracking_event_id')->nullable()->after('author_id')->constrained('tracking_events')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations. Fails while any user has more than one Moderator chat, as the old unique forbids it.
     */
    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('tracking_event_id');
            $table->dropConstrainedForeignId('author_id');
        });

        Schema::table('conversations', function (Blueprint $table): void {
            $table->unique(['user1_id', 'user2_id']);
            $table->dropUnique(['user1_id', 'user2_id', 'moderator_chat_number']);
            $table->dropColumn('moderator_chat_number');
        });
    }
};
