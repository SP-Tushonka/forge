<?php

declare(strict_types=1);

return [

    'enabled' => (bool) env('DISCORD_PANEL_ENABLED', false),

    'guild_id' => env('DISCORD_PANEL_GUILD_ID'),

    'channel_id' => env('DISCORD_PANEL_CHANNEL_ID'),

    'channel_name' => env('DISCORD_PANEL_CHANNEL_NAME'),

    'invite_url' => env('DISCORD_PANEL_INVITE_URL'),

    'access_role_name' => env('DISCORD_PANEL_ACCESS_ROLE_NAME'),

    'heartbeat_stale_seconds' => 300,

    'page_size' => 50,

    'reconcile_max_new' => 200,

    'reconcile_max_ids' => 200,

    'picker_limit' => 20,

    'older_per_minute' => 30,

    'reconcile_per_minute' => 120,

    'requests_per_hour' => 5,

];
