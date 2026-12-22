<?php

declare(strict_types=1);

namespace App\Support\DataTransferObjects;

final readonly class ReportLinkResult
{
    public const string NOT_LOGGED = 'This action was not logged as a moderation action, so it was not linked to the report.';

    public const string ALREADY_LINKED = 'This action is already linked to Report #%d.';

    public const string CLOSED_MEANWHILE = 'This report was closed in the meantime.';

    public function __construct(
        public int $linked,
        public bool $closedMeanwhile,
    ) {}

    public function warning(): ?string
    {
        if ($this->linked === 0) {
            return self::NOT_LOGGED;
        }

        return $this->closedMeanwhile ? self::CLOSED_MEANWHILE : null;
    }
}
