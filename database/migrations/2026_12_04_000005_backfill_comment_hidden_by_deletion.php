<?php

declare(strict_types=1);

use App\Models\Comment;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('comments')
            ->whereNotNull('deleted_at')
            ->orWhere('hidden_by_deletion', true)
            ->selectRaw('distinct coalesce(root_id, id) as thread_id')
            ->pluck('thread_id')
            ->each(function (mixed $threadId): void {
                if (is_numeric($threadId)) {
                    Comment::refreshThreadVisibility((int) $threadId);
                }
            });
    }

    public function down(): void {}
};
