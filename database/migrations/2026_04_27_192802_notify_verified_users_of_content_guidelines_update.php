<?php

declare(strict_types=1);

use App\Models\Scopes\ExcludeSystemUsersScope;
use App\Models\User;
use App\Notifications\ContentGuidelinesUpdatedNotification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Notification;

return new class extends Migration
{
    public function up(): void
    {
        // The scope reads users.system_key, which a later migration adds.

        // In non-production environments cap the recipient list so importing the prod DB does not flood Herd's mail
        // system with thousands of messages. Always include the clodan account... because reasons. Shut up! Go away.
        if (! app()->environment('production')) {
            $clodan = User::query()
                ->withoutGlobalScope(ExcludeSystemUsersScope::class)
                ->whereNotNull('email_verified_at')
                ->where('name', 'clodan')
                ->first();

            $clodanId = $clodan?->id;

            $recipients = User::query()
                ->withoutGlobalScope(ExcludeSystemUsersScope::class)
                ->whereNotNull('email_verified_at')
                ->when($clodanId, fn ($query) => $query->where('id', '!=', $clodanId))
                ->limit($clodan instanceof User ? 4 : 5)
                ->get();

            if ($clodan instanceof User) {
                $recipients->prepend($clodan);
            }

            Notification::send($recipients, new ContentGuidelinesUpdatedNotification);

            return;
        }

        User::query()
            ->withoutGlobalScope(ExcludeSystemUsersScope::class)
            ->whereNotNull('email_verified_at')
            ->chunkById(500, function ($users): void {
                Notification::send($users, new ContentGuidelinesUpdatedNotification);
            });
    }

    public function down(): void
    {
        // One-shot announcement; all go, no reverse.
    }
};
