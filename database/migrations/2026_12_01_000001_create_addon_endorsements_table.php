<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('addon_endorsements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('addon_id')->constrained('addons')->cascadeOnDelete();

            // Set once, on the first endorsement, and never moved again, so withdrawing and re-adding an
            // endorsement cannot reset the anchor.
            $table->timestamp('endorsed_at');

            // Null while the endorsement stands. Set when it is withdrawn; the row itself is kept forever so that
            // endorsed_at survives and a later re-endorsement reuses the original anchor.
            $table->timestamp('revoked_at')->nullable();

            $table->timestamps();

            // One row per user per addon. Re-endorsing revives the existing row rather than inserting a second one.
            $table->unique(['user_id', 'addon_id']);

            // Per-addon active counts, for the denormalised addons.endorsements_count recalculation.
            $table->index(['addon_id', 'revoked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('addon_endorsements');
    }
};
