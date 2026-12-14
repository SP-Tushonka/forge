<?php

declare(strict_types=1);

namespace App\Support\Discord;

use Laravel\Socialite\Contracts\User as ProviderUser;

final readonly class DiscordIdentity
{
    public function __construct(
        public string $id,
        public string $name,
        public string $nickname,
        public string $email,
        public string $avatar,
        public ?bool $mfaEnabled,
        public bool $emailVerified,
    ) {}

    public static function fromProviderUser(ProviderUser $user): self
    {
        /** @var \Laravel\Socialite\Two\User $user */
        $data = (array) $user->user;

        return new self(
            id: (string) $user->getId(),
            name: $user->getName() ?? '',
            nickname: $user->getNickname() ?? '',
            email: mb_trim($user->getEmail() ?? ''),
            avatar: $user->getAvatar() ?? '',
            mfaEnabled: isset($data['mfa_enabled']) ? (bool) $data['mfa_enabled'] : null,
            emailVerified: ($data['verified'] ?? null) === true,
        );
    }

    /**
     * @param  array{id: string, name?: string, nickname?: string, email?: string, avatar?: string, mfaEnabled?: bool|null, emailVerified?: bool}  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: (string) $data['id'],
            name: (string) ($data['name'] ?? ''),
            nickname: (string) ($data['nickname'] ?? ''),
            email: (string) ($data['email'] ?? ''),
            avatar: (string) ($data['avatar'] ?? ''),
            mfaEnabled: isset($data['mfaEnabled']) ? (bool) $data['mfaEnabled'] : null,
            emailVerified: (bool) ($data['emailVerified'] ?? false),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'nickname' => $this->nickname,
            'email' => $this->email,
            'avatar' => $this->avatar,
            'mfaEnabled' => $this->mfaEnabled,
            'emailVerified' => $this->emailVerified,
        ];
    }
}
