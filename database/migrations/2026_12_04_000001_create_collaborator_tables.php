<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::rename('additional_authors', 'collaborators');

        Schema::create('collaborator_permissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('collaborator_id')->constrained('collaborators')->cascadeOnDelete();
            $table->string('permission', 50);

            $table->unique(['collaborator_id', 'permission']);
        });

        Schema::create('collaborator_invitations', function (Blueprint $table): void {
            $table->id();
            $table->morphs('authorable');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invited_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('permissions');
            $table->timestamps();

            $table->unique(['authorable_type', 'authorable_id', 'user_id'], 'unique_collaborator_invitation');
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('collaborator_invitations');
        Schema::dropIfExists('collaborator_permissions');

        Schema::rename('collaborators', 'additional_authors');
    }
};
