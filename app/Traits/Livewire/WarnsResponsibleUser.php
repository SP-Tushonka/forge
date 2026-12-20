<?php

declare(strict_types=1);

namespace App\Traits\Livewire;

trait WarnsResponsibleUser
{
    use IssuesModerationWarnings;

    public bool $moderationWarn = false;

    public ?int $moderationWarnUserId = null;

    protected function resetModerationWarning(): void
    {
        $this->reset('moderationWarn', 'moderationWarnUserId');
    }
}
