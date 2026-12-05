<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('comment_bans', function (Blueprint $table): void {
            $table->id();
            $table->morphs('bannable');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('banned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 500)->nullable();

            // Null means permanent. Expiry is checked on read, so nothing has to sweep old rows.
            $table->timestamp('expires_at')->nullable();

            $table->timestamps();

            $table->unique(['bannable_type', 'bannable_id', 'user_id'], 'unique_comment_ban');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('comment_bans');
    }
};
