<?php

declare(strict_types=1);

use App\Enums\TrackingEventType;
use App\Facades\Track;
use App\Models\Comment;
use App\Models\Mod;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config([
        'queue.default' => 'sync',
        'discord-alerts.webhook_urls.moderation' => 'https://discord.com/api/webhooks/test-moderation',
    ]);
    Http::fake(['discord.com/*' => Http::response('', 204)]);

    $this->actingAs(User::factory()->admin()->create());
    $this->target = User::factory()->create();
});

it('posts allowlisted moderation actions', function (): void {
    Track::eventSync(TrackingEventType::USER_WARN, $this->target, isModerationAction: true, reason: 'Rude');

    Http::assertSentCount(1);
});

it('ignores actions not flagged as moderation', function (): void {
    Track::eventSync(TrackingEventType::ISSUE_BAN, Mod::factory()->create(), ['banned_user_id' => $this->target->id]);

    Http::assertNothingSent();
});

it('ignores comment moderation', function (): void {
    Track::eventSync(TrackingEventType::COMMENT_MARK_SPAM, Comment::factory()->create(), isModerationAction: true);

    Http::assertNothingSent();
});

it('posts nothing without a webhook', function (): void {
    config(['discord-alerts.webhook_urls.moderation' => null]);

    Track::eventSync(TrackingEventType::USER_WARN, $this->target, isModerationAction: true);

    Http::assertNothingSent();
});

it('posts nothing when the action rolls back', function (): void {
    try {
        DB::transaction(function (): void {
            Track::eventSync(TrackingEventType::USER_WARN, $this->target, isModerationAction: true);

            throw new RuntimeException('Action failed');
        });
    } catch (RuntimeException) {
    }

    Http::assertNothingSent();
});
