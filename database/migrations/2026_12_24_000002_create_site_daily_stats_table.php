<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Site-wide totals, one row per UTC day, kind (mod or addon) and SPT line. Kept forever, so there are no foreign keys: a
 * deleted mod must not change a past day.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_daily_stats', function (Blueprint $table): void {
            $table->id();
            $table->date('date');
            $table->string('kind', 10);
            $table->unsignedSmallInteger('spt_line');
            $table->unsignedInteger('new_items')->default(0);
            $table->unsignedInteger('updates')->default(0);
            $table->unsignedInteger('downloads')->default(0);
            $table->unsignedInteger('views')->default(0);
            $table->unsignedBigInteger('bytes')->default(0);
            $table->unsignedInteger('files_without_size')->default(0);
            $table->timestamps();

            $table->unique(['date', 'kind', 'spt_line'], 'site_daily_stats_date_kind_line_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_daily_stats');
    }
};
