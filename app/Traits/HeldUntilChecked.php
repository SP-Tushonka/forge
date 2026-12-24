<?php

declare(strict_types=1);

namespace App\Traits;

use App\Enums\VerificationStatus;
use App\Enums\VerificationTrigger;
use App\Models\User;
use App\Models\VirusTotalLink;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * For models whose file has to pass its check before the public can see them.
 *
 * @mixin Model
 */
trait HeldUntilChecked
{
    /**
     * A check that got stuck stops locking its build after this long.
     */
    public const int LOCK_MINUTES = 60;

    public function isHeld(): bool
    {
        return $this->held_at !== null;
    }

    /**
     * Hold it without saving. The outcome of an earlier check goes too, because it no longer counts.
     */
    public function markHeld(): static
    {
        return $this->fill(['held_at' => now(), 'verification_status' => null, 'last_verified_at' => null]);
    }

    /**
     * Forget, without saving, what is known about the file behind the old link.
     */
    public function forgetFile(): static
    {
        return $this->fill([
            'etag' => null,
            'last_modified_header' => null,
            'verification_status' => null,
            'last_verified_at' => null,
        ]);
    }

    /**
     * Whether a check of this build is queued or running. Background re-checks of a live build don't count, because a
     * checker update queues thousands of them at once.
     */
    public function isBeingChecked(): bool
    {
        $ignored = $this->isHeld() ? [] : VerificationTrigger::background();

        return $this->verificationResults()
            ->whereIn('status', [VerificationStatus::Pending, VerificationStatus::Running])
            ->where('created_at', '>=', now()->subMinutes(self::LOCK_MINUTES))
            ->whereNotIn('trigger', $ignored)
            ->exists();
    }

    public function isLockedFor(?User $user): bool
    {
        return ! ($user?->isModOrAdmin() ?? false) && $this->isBeingChecked();
    }

    /**
     * The hashes of the files its VirusTotal links are scans of.
     *
     * @return list<string>
     */
    public function linkedScans(): array
    {
        return VirusTotalLink::scansIn($this->virusTotalLinks()->get()->map(fn (VirusTotalLink $link): string => $link->url)->all());
    }

    /**
     * Query scope for enabled rows whose file isn't waiting for its check.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    #[Scope]
    protected function available(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('disabled'), false)
            ->whereNull($query->qualifyColumn('held_at'));
    }
}
