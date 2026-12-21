<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The addon counterparts of mod_daily_stats, mod_version_daily_downloads and mod_country_daily_downloads.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('addon_daily_stats', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('addon_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->unsignedInteger('downloads')->default(0);
            $table->unsignedInteger('views')->default(0);
            $table->timestamps();

            $table->unique(['addon_id', 'date'], 'addon_daily_stats_addon_date_unique');
        });

        Schema::create('addon_version_daily_downloads', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('addon_version_id')->constrained()->cascadeOnDelete();
            $table->foreignId('addon_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->unsignedInteger('downloads')->default(0);
            $table->timestamps();

            $table->unique(['addon_version_id', 'date'], 'addon_version_daily_downloads_version_date_unique');
            $table->index(['addon_id', 'date'], 'addon_version_daily_downloads_addon_date_index');
        });

        Schema::create('addon_country_daily_downloads', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('addon_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->char('country_code', 2);
            $table->unsignedInteger('downloads')->default(0);
            $table->timestamps();

            $table->unique(['addon_id', 'date', 'country_code'], 'addon_country_daily_downloads_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('addon_country_daily_downloads');
        Schema::dropIfExists('addon_version_daily_downloads');
        Schema::dropIfExists('addon_daily_stats');
    }
};
