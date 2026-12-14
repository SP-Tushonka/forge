<?php

declare(strict_types=1);

use App\Exceptions\DiscordLinkRefusedException;
use App\Models\OAuthConnection;
use App\Models\User;
use App\Services\DiscordLinkService;
use App\Support\Discord\DiscordIdentity;
use Illuminate\Support\Facades\Queue;

/**
 * @param  array<string, mixed>  $overrides
 */
function identity(array $overrides = []): DiscordIdentity
{
    return DiscordIdentity::fromArray([
        'id' => '111',
        'name' => 'Discord User',
        'email' => 'discord@example.com',
        'emailVerified' => true,
        ...$overrides,
    ]);
}

it('refuses when the member already has a Discord connection', function (): void {
    $user = discordUser(222);

    expect(resolve(DiscordLinkService::class)->refusal($user, identity()))
        ->toBe(DiscordLinkService::ACCOUNT_HAS_DISCORD);
});

it('refuses a Discord account linked to another member', function (): void {
    discordUser(111);

    expect(resolve(DiscordLinkService::class)->refusal(User::factory()->create(), identity()))
        ->toBe(DiscordLinkService::ALREADY_LINKED_ELSEWHERE);
});

it('refuses an unverified Discord email', function (): void {
    expect(resolve(DiscordLinkService::class)->refusal(User::factory()->create(), identity(['emailVerified' => false])))
        ->toBe(DiscordLinkService::EMAIL_UNVERIFIED);
});

it('allows a fresh member and a fresh Discord account', function (): void {
    expect(resolve(DiscordLinkService::class)->refusal(User::factory()->create(), identity()))->toBeNull();
});

it('matches emails regardless of case and surrounding spaces', function (): void {
    $user = User::factory()->create(['email' => 'alex@example.com']);
    $service = resolve(DiscordLinkService::class);

    expect($service->emailMatches($user, identity(['email' => ' Alex@Example.COM '])))->toBeTrue()
        ->and($service->emailMatches($user, identity(['email' => 'other@example.com'])))->toBeFalse();
});

it('links the account without touching the avatar', function (): void {
    Queue::fake();
    $user = User::factory()->create();

    $connection = resolve(DiscordLinkService::class)->link($user, identity(['avatar' => 'https://cdn.example.com/a.png']));

    expect($connection->provider)->toBe('discord')
        ->and($connection->provider_id)->toBe('111')
        ->and($connection->email)->toBe('discord@example.com')
        ->and($user->oAuthConnections()->where('provider', 'discord')->count())->toBe(1);

    Queue::assertNothingPushed();
});

it('refuses to link when the Discord account was linked meanwhile', function (): void {
    $user = User::factory()->create();
    $service = resolve(DiscordLinkService::class);
    $identity = identity();

    expect($service->refusal($user, $identity))->toBeNull();

    discordUser(111);

    expect(fn () => $service->link($user, $identity))
        ->toThrow(DiscordLinkRefusedException::class, DiscordLinkService::ALREADY_LINKED_ELSEWHERE)
        ->and($user->oAuthConnections()->count())->toBe(0);
});

it('maps a unique key violation during the insert to the already linked refusal', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();

    OAuthConnection::creating(function () use ($other): void {
        OAuthConnection::withoutEvents(fn () => OAuthConnection::factory()->for($other)->create(['provider' => 'discord', 'provider_id' => '111']));
    });

    expect(fn () => resolve(DiscordLinkService::class)->link($user, identity()))
        ->toThrow(DiscordLinkRefusedException::class, DiscordLinkService::ALREADY_LINKED_ELSEWHERE)
        ->and($user->oAuthConnections()->count())->toBe(0);
});

it('returns a pending link only to its owner before it expires', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $service = resolve(DiscordLinkService::class);

    $service->storePending($owner, identity(), '/somewhere');

    expect($service->pending($owner)['identity']->id)->toBe('111')
        ->and($service->pending($owner)['return'])->toBe('/somewhere')
        ->and($service->pending($other))->toBeNull();

    $service->storePending($owner, identity(), null);
    $this->travel(601)->seconds();

    expect($service->pending($owner))->toBeNull()
        ->and(session()->has(DiscordLinkService::PENDING))->toBeFalse();
});
