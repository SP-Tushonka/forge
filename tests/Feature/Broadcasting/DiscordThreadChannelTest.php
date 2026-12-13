<?php

declare(strict_types=1);

use App\Models\DiscordBotStatus;
use App\Models\DiscordViewer;
use Illuminate\Support\Facades\Broadcast;

beforeEach(function (): void {
    config(['discord-panel.enabled' => true]);
    DiscordBotStatus::factory()->healthy()->create();
    DiscordViewer::factory()->create(['discord_user_id' => 1449152187339276299]);
});

it('lets a viewer subscribe to the thread channel and refuses a non-viewer', function (): void {
    $threadId = (string) panelMod()->approvedDiscordThread->discord_thread_id;
    $authorize = Broadcast::getChannels()->get('discord-thread.{threadId}');

    expect($authorize(discordUser(1449152187339276299), $threadId))->toBeTrue()
        ->and($authorize(discordUser(1449152187339276301), $threadId))->toBeFalse();
});
