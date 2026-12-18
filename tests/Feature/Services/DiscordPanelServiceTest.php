<?php

declare(strict_types=1);

use App\Enums\DiscordPanelAccess;
use App\Models\DiscordBotStatus;
use App\Models\DiscordThread;
use App\Models\DiscordViewer;
use App\Models\Mod;
use App\Models\ModDiscordThread;
use App\Models\OAuthConnection;
use App\Models\User;
use App\Services\DiscordPanelService;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    config(['discord-panel.enabled' => true]);
    $this->freezeSecond();
    $this->service = new DiscordPanelService;
});

it('is hidden when the feature is off', function (): void {
    config(['discord-panel.enabled' => false]);
    DiscordBotStatus::factory()->healthy()->create();

    expect($this->service->access(null, panelMod()))->toBe(DiscordPanelAccess::Hidden);
});

it('is hidden without an approved row', function (): void {
    DiscordBotStatus::factory()->healthy()->create();

    expect($this->service->access(null, panelMod(state: 'pending')))->toBe(DiscordPanelAccess::Hidden)
        ->and($this->service->access(null, Mod::factory()->create()))->toBe(DiscordPanelAccess::Hidden);
});

it('is hidden when the thread row was deleted in Discord', function (): void {
    DiscordBotStatus::factory()->healthy()->create();
    $mod = panelMod();
    DiscordThread::query()->delete();

    expect($this->service->access(null, $mod->fresh()))->toBe(DiscordPanelAccess::Hidden);
});

it('serves a thread that is still backfilling', function (): void {
    DiscordBotStatus::factory()->healthy()->create();
    DiscordViewer::factory()->create(['discord_user_id' => 1449152187339276299]);
    $mod = panelMod(['backfilled_at' => null]);

    expect($this->service->access(discordUser(1449152187339276299), $mod))->toBe(DiscordPanelAccess::Viewer)
        ->and($this->service->servableThread($mod)?->id)->toBe($mod->approvedDiscordThread->discord_thread_id);
});

it('is unavailable without a status row', function (): void {
    expect($this->service->access(null, panelMod()))->toBe(DiscordPanelAccess::Unavailable);
});

it('is unavailable when the bot is misconfigured', function (): void {
    DiscordBotStatus::factory()->misconfigured()->create();

    expect($this->service->access(null, panelMod()))->toBe(DiscordPanelAccess::Unavailable);
});

it('treats a 300 second old heartbeat as healthy and 301 as stale', function (): void {
    DiscordBotStatus::factory()->create(['beat_at' => now()->subSeconds(300)]);
    expect($this->service->botHealthy())->toBeTrue();

    DiscordBotStatus::query()->update(['beat_at' => now()->subSeconds(301)]);
    expect($this->service->botHealthy())->toBeFalse()
        ->and($this->service->access(null, panelMod()))->toBe(DiscordPanelAccess::Unavailable);
});

it('judges the heartbeat age whatever the database session time zone', function (): void {
    DB::statement("SET time_zone = '+00:00'");
    DiscordBotStatus::factory()->create(['beat_at' => now()->subSeconds(400)]);

    try {
        // A session ahead of UTC reads the TIMESTAMP five hours later than the bot wrote it.
        DB::statement("SET time_zone = '+05:00'");

        expect($this->service->botHealthy())->toBeFalse();
    } finally {
        DB::statement('SET time_zone = DEFAULT');
    }
})->skip(fn (): bool => config('database.default') !== 'mysql', 'Only MySQL converts TIMESTAMP columns to the session time zone.');

it('shows a guest the sign in prompt', function (): void {
    DiscordBotStatus::factory()->healthy()->create();

    expect($this->service->access(null, panelMod()))->toBe(DiscordPanelAccess::Guest);
});

it('reports a user without a Discord connection as not linked', function (): void {
    DiscordBotStatus::factory()->healthy()->create();
    $user = User::factory()->create();
    OAuthConnection::factory()->for($user)->create(['provider' => 'google']);

    expect($this->service->access($user, panelMod()))->toBe(DiscordPanelAccess::NotLinked);
});

it('reports a linked user who cannot see the channel as not a viewer', function (): void {
    DiscordBotStatus::factory()->healthy()->create();

    expect($this->service->access(discordUser(1449152187339276299), panelMod()))->toBe(DiscordPanelAccess::NotViewer);
});

it('reports a linked viewer as a viewer', function (): void {
    DiscordBotStatus::factory()->healthy()->create();
    DiscordViewer::factory()->create(['discord_user_id' => 1449152187339276299]);

    expect($this->service->access(discordUser(1449152187339276299), panelMod()))->toBe(DiscordPanelAccess::Viewer);
});

it('treats a user as a viewer when only their second Discord connection can view', function (): void {
    DiscordViewer::factory()->create(['discord_user_id' => 1449152187339276300]);
    $user = discordUser(1449152187339276299, 1449152187339276300);

    expect($this->service->discordIds($user)->all())->toEqualCanonicalizing([1449152187339276299, 1449152187339276300])
        ->and($this->service->isViewer($user))->toBeTrue();
});

it('skips Discord connections whose ID does not parse', function (): void {
    $user = discordUser(1449152187339276299);
    OAuthConnection::factory()->for($user)->create(['provider' => 'discord', 'provider_id' => '12345']);

    expect($this->service->discordIds($user)->all())->toBe([1449152187339276299]);
});

describe('canSubscribe', function (): void {
    beforeEach(function (): void {
        DiscordBotStatus::factory()->healthy()->create();
        DiscordViewer::factory()->create(['discord_user_id' => 1449152187339276299]);
        $this->viewer = discordUser(1449152187339276299);
    });

    it('allows a viewer on an approved, backfilled thread', function (): void {
        $mod = panelMod();

        expect($this->service->canSubscribe($this->viewer, (string) $mod->approvedDiscordThread->discord_thread_id))->toBeTrue();
    });

    it('allows a viewer on a thread that is still backfilling', function (): void {
        $mod = panelMod(['backfilled_at' => null]);

        expect($this->service->canSubscribe($this->viewer, (string) $mod->approvedDiscordThread->discord_thread_id))->toBeTrue();
    });

    it('rejects a thread deleted in Discord', function (): void {
        $mod = panelMod();
        $threadId = (string) $mod->approvedDiscordThread->discord_thread_id;
        DiscordThread::query()->delete();

        expect($this->service->canSubscribe($this->viewer, $threadId))->toBeFalse();
    });

    it('rejects IDs that are not snowflake strings', function (): void {
        expect($this->service->canSubscribe($this->viewer, 'abc'))->toBeFalse()
            ->and($this->service->canSubscribe($this->viewer, '1e18'))->toBeFalse();
    });

    it('rejects a thread with only a pending row', function (): void {
        $mod = panelMod(state: 'pending');

        expect($this->service->canSubscribe($this->viewer, (string) $mod->discordThreadRequests()->first()->discord_thread_id))->toBeFalse();
    });

    it('rejects a revoked row', function (): void {
        $mod = panelMod(state: 'revoked');

        expect($this->service->canSubscribe($this->viewer, (string) $mod->discordThreadRequests()->first()->discord_thread_id))->toBeFalse();
    });

    it('rejects an unhealthy bot', function (): void {
        $mod = panelMod();
        DiscordBotStatus::query()->update(['beat_at' => now()->subSeconds(301)]);

        expect($this->service->canSubscribe($this->viewer, (string) $mod->approvedDiscordThread->discord_thread_id))->toBeFalse();
    });

    it('rejects a user who is not a viewer', function (): void {
        $mod = panelMod();

        expect($this->service->canSubscribe(discordUser(1449152187339276301), (string) $mod->approvedDiscordThread->discord_thread_id))->toBeFalse();
    });

    it('rejects a thread approved only on a disabled mod the user cannot view', function (): void {
        $mod = panelMod();
        $mod->update(['disabled' => true]);

        expect($this->service->canSubscribe($this->viewer, (string) $mod->approvedDiscordThread->discord_thread_id))->toBeFalse();
    });

    it('allows a thread approved on two mods when the user can view one', function (): void {
        $hidden = panelMod();
        $hidden->update(['disabled' => true]);

        $threadId = $hidden->approvedDiscordThread->discord_thread_id;
        ModDiscordThread::factory()->approved()->create(['mod_id' => visibleMod()->id, 'discord_thread_id' => $threadId]);

        expect($this->service->canSubscribe($this->viewer, (string) $threadId))->toBeTrue();
    });
});
