<?php

declare(strict_types=1);

namespace App\Traits;

use App\Enums\PublishingBlockKind;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;

/**
 * @mixin Model
 */
trait GuardsPublishDate
{
    /**
     * Whether a publishing block on the owner stops anyone from giving this a publish date.
     */
    public function publishingRefused(): bool
    {
        // The owner of a mod or addon that a block unpublished can be gone, which leaves only the remembered date.
        if ($this->owner_id === null) {
            return $this->pre_block_published_at !== null;
        }

        // Queried fresh, because a loaded owner relation can be stale or hold too few columns to read the role.
        return User::query()->find($this->owner_id)?->isBlockedFromPublishing(PublishingBlockKind::for($this)) ?? false;
    }

    public function publishingRefusedMessage(): string
    {
        $noun = ['noun' => PublishingBlockKind::for($this)->noun(1)];

        // Only a remembered date shows that staff unpublished it. A draft was never taken down.
        return $this->pre_block_published_at === null
            ? __("This :noun can't be published right now.", $noun)
            : __("This :noun was unpublished by staff. It can't be published right now.", $noun);
    }

    public function guardPublishDate(): void
    {
        if (! $this->isDirty('published_at') || $this->published_at === null) {
            return;
        }

        throw_if($this->publishingRefused(), AuthorizationException::class, $this->publishingRefusedMessage());

        $this->pre_block_published_at = null;
    }
}
