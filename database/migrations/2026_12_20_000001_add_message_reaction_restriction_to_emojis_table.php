<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('emojis', function (Blueprint $table): void {
            $table->boolean('allow_message_reactions')->default(true)->after('allow_mod_description');
        });
    }

    public function down(): void
    {
        Schema::table('emojis', function (Blueprint $table): void {
            $table->dropColumn('allow_message_reactions');
        });
    }
};
