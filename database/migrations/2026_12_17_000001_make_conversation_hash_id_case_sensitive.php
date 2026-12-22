<?php

declare(strict_types=1);

use App\Models\Conversation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Two ids can encode to hashes that differ only by case (9yyb9BlG, 9YYb9BlG). A case-insensitive unique index
     * rejects the second one, and that conversation is left without a hash. MySQL only: Postgres and SQLite already
     * compare case-sensitively. There is no down(), because the old collation can't hold such pairs.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        Schema::table('conversations', function (Blueprint $table): void {
            $table->string('hash_id')->nullable()->charset('utf8mb4')->collation('utf8mb4_bin')->change();
        });

        foreach (DB::table('conversations')->whereNull('hash_id')->pluck('id') as $id) {
            if (! is_numeric($id)) {
                continue;
            }

            DB::table('conversations')
                ->where('id', $id)
                ->update(['hash_id' => Conversation::generateHashId((int) $id)]);
        }
    }
};
