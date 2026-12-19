<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\DiscordLinkRefusedException;
use App\Models\OAuthConnection;
use App\Models\User;
use App\Support\Discord\DiscordIdentity;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final readonly class DiscordLinkService
{
    public const string ALREADY_LINKED_ELSEWHERE = 'This Discord account is already linked to another Forge account. It must be unlinked from that account before you can link it here.';

    public const string ACCOUNT_HAS_DISCORD = 'Your account already has a Discord account linked. Remove it before linking a different one.';

    public const string EMAIL_UNVERIFIED = 'Discord has not verified the email address on this Discord account. Verify it on Discord, then try again.';

    public const string FAILED = 'Discord linking was cancelled or failed. Please try again.';

    public const string EXPIRED = 'This link request has expired. Please link your Discord account again.';

    public const string LINKED = 'Your Discord account is now linked.';

    public const string INTENT = 'discord_link_intent';

    public const string PENDING = 'discord_link_pending';

    public const string STATUS = 'discord_link_status';

    private const int PENDING_LIFETIME_SECONDS = 600;

    public function refusal(User $user, DiscordIdentity $identity): ?string
    {
        if ($user->oAuthConnections()->where('provider', 'discord')->exists()) {
            return self::ACCOUNT_HAS_DISCORD;
        }

        if (OAuthConnection::query()->where('provider', 'discord')->where('provider_id', $identity->id)->exists()) {
            return self::ALREADY_LINKED_ELSEWHERE;
        }

        if (! $identity->emailVerified || $identity->email === '') {
            return self::EMAIL_UNVERIFIED;
        }

        return null;
    }

    public function emailMatches(User $user, DiscordIdentity $identity): bool
    {
        return mb_strtolower(mb_trim($user->email)) === mb_strtolower(mb_trim($identity->email));
    }

    /**
     * @throws DiscordLinkRefusedException
     */
    public function link(User $user, DiscordIdentity $identity): OAuthConnection
    {
        try {
            return DB::transaction(function () use ($user, $identity): OAuthConnection {
                $message = $this->refusal($user, $identity);

                if ($message !== null) {
                    throw DiscordLinkRefusedException::because($message);
                }

                return $user->oAuthConnections()->create([
                    'provider' => 'discord',
                    'provider_id' => $identity->id,
                    'nickname' => $identity->nickname,
                    'name' => $identity->name,
                    'email' => $identity->email,
                    'avatar' => $identity->avatar,
                    'mfa_enabled' => $identity->mfaEnabled,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw DiscordLinkRefusedException::because(self::ALREADY_LINKED_ELSEWHERE);
        }
    }

    public function storePending(User $user, DiscordIdentity $identity, ?string $return): void
    {
        session()->put(self::PENDING, [
            'user_id' => $user->getKey(),
            'identity' => $identity->toArray(),
            'return' => $return,
            'expires_at' => now()->addSeconds(self::PENDING_LIFETIME_SECONDS)->getTimestamp(),
        ]);
    }

    /**
     * @return array{identity: DiscordIdentity, return: ?string}|null
     */
    public function pending(User $user): ?array
    {
        /** @var array{user_id: int|string, identity: array{id: string, name?: string, nickname?: string, email?: string, avatar?: string, mfaEnabled?: bool|null, emailVerified?: bool}, return: string|null, expires_at: int}|null $pending */
        $pending = session()->get(self::PENDING);

        if (! is_array($pending)) {
            return null;
        }

        if ($pending['user_id'] !== $user->getKey() || $pending['expires_at'] < now()->getTimestamp()) {
            $this->forgetPending();

            return null;
        }

        return [
            'identity' => DiscordIdentity::fromArray($pending['identity']),
            'return' => $pending['return'],
        ];
    }

    public function forgetPending(): void
    {
        session()->forget(self::PENDING);
    }

    public function flashStatus(string $variant, string $message): void
    {
        session()->flash(self::STATUS, ['variant' => $variant, 'message' => $message]);
    }
}
