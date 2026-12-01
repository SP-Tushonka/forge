<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Addon;
use App\Models\AddonEndorsement;
use App\Models\Mod;
use App\Models\ModEndorsement;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Owns every write to mod_endorsements and addon_endorsements.
 *
 * The one rule this class exists to enforce: endorsed_at is written exactly once, when a user first endorses a mod or
 * addon, and is never written again. Withdrawing an endorsement sets revoked_at and leaves the row in place, so a later
 * re-endorsement revives that original anchor instead of minting a fresh date. That is what stops a user from
 * cycling their endorsement to keep a mod inside the 7 or 30 day leaderboards.
 *
 * Every write is a conditional single statement rather than a read-then-write, so two concurrent clicks cannot
 * double count. insertOrIgnore is used in place of catching a unique violation: on PostgreSQL a failed statement
 * aborts the surrounding transaction, which in tests is the suite's own wrapping transaction.
 */
final class EndorsementService
{
    /**
     * Flip the endorsement state and report where it landed.
     */
    public function toggle(User $user, Mod|Addon $endorsable): bool
    {
        if ($this->isEndorsedBy($user, $endorsable)) {
            $this->revoke($user, $endorsable);

            return false;
        }

        $this->endorse($user, $endorsable);

        return true;
    }

    /**
     * Endorse a mod or addon, reusing the original anchor if this user has endorsed it before.
     *
     * @return bool whether this call is what made the endorsement active
     */
    public function endorse(User $user, Mod|Addon $endorsable): bool
    {
        [$table, $column] = $this->storage($endorsable);
        $now = now();

        $inserted = DB::table($table)->insertOrIgnore([
            'user_id' => $user->id,
            $column => $endorsable->id,
            'endorsed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($inserted > 0) {
            $endorsable->incrementEndorsements();

            return true;
        }

        // A row already exists. Revive it only if it is currently withdrawn, and leave endorsed_at untouched.
        $revived = DB::table($table)
            ->where('user_id', $user->id)
            ->where($column, $endorsable->id)
            ->whereNotNull('revoked_at')
            ->update(['revoked_at' => null, 'updated_at' => $now]);

        if ($revived > 0) {
            $endorsable->incrementEndorsements();

            return true;
        }

        return false;
    }

    /**
     * Withdraw an endorsement, keeping the row so its anchor survives.
     *
     * @return bool whether this call is what withdrew it
     */
    public function revoke(User $user, Mod|Addon $endorsable): bool
    {
        [$table, $column] = $this->storage($endorsable);
        $now = now();

        $revoked = DB::table($table)
            ->where('user_id', $user->id)
            ->where($column, $endorsable->id)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => $now, 'updated_at' => $now]);

        if ($revoked === 0) {
            return false;
        }

        $endorsable->decrementEndorsements();

        return true;
    }

    /**
     * Whether this user's endorsement of this mod or addon currently stands.
     */
    public function isEndorsedBy(User $user, Mod|Addon $endorsable): bool
    {
        [, $column] = $this->storage($endorsable);

        $query = $endorsable instanceof Mod ? ModEndorsement::query() : AddonEndorsement::query();

        return $query
            ->active()
            ->where('user_id', $user->id)
            ->where($column, $endorsable->id)
            ->exists();
    }

    /**
     * @return array{0: string, 1: string} the endorsements table and its foreign key column
     */
    private function storage(Mod|Addon $endorsable): array
    {
        return $endorsable instanceof Mod
            ? ['mod_endorsements', 'mod_id']
            : ['addon_endorsements', 'addon_id'];
    }
}
