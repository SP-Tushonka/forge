<?php

declare(strict_types=1);

use App\Enums\ModDiscordThreadStatus;

it('colours each status badge', function (ModDiscordThreadStatus $status, string $colour): void {
    expect($status->badgeColor())->toBe($colour);
})->with([
    [ModDiscordThreadStatus::Pending, 'zinc'],
    [ModDiscordThreadStatus::Approved, 'green'],
    [ModDiscordThreadStatus::Denied, 'red'],
    [ModDiscordThreadStatus::Revoked, 'red'],
    [ModDiscordThreadStatus::Withdrawn, 'zinc'],
    [ModDiscordThreadStatus::Removed, 'zinc'],
]);
