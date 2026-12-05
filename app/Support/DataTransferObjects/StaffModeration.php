<?php

declare(strict_types=1);

namespace App\Support\DataTransferObjects;

/**
 * What staff must give when they change a team they could not change without their staff powers: the reason for the
 * moderation log and the message posted to the affected users' Moderator Chat.
 */
final readonly class StaffModeration
{
    public function __construct(
        public string $reason,
        public string $userMessage,
    ) {}
}
