<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // No down(): old code works with the wider column, and shrinking it would fail on a long link.
    public function up(): void
    {
        Schema::table('verification_results', function (Blueprint $table): void {
            $table->string('download_url', 500)->change();
        });
    }
};
