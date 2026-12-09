<?php

declare(strict_types=1);

use App\Support\ModVersionBuildBackfill;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        ModVersionBuildBackfill::run();
    }

    public function down(): void
    {
        // Deliberately empty: the backfill never changes the version rows it copies from.
    }
};
