<?php

declare(strict_types=1);

use App\Models\Mod;
use App\Models\OAuthConnection;
use App\Models\User;
use App\Services\DiscordLinkService;
use App\Support\Discord\DiscordIdentity;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

function pendingIdentity(string $id = '123456', string $email = 'other@example.com'): DiscordIdentity
{
    return new DiscordIdentity(
        id: $id,
        name: 'Discord Person',
        nickname: 'discordperson',
        email: $email,
        avatar: 'https://cdn.example.com/avatar.png',
        mfaEnabled: false,
        emailVerified: true,
    );
}

it('offers the link button to a member with a password and no Discord', function (): void {
    $this->actingAs(User::factory()->create());

    Livewire::test('profile.manage-oauth-connections')
        ->assertSeeHtml('href="'.e(route('discord.link')).'"')
        ->assertSee('Link Discord account');
});

it('hides the link button once Discord is linked', function (): void {
    $this->actingAs(discordUser(1));

    Livewire::test('profile.manage-oauth-connections')
        ->assertDontSee('Link Discord account');
});

it('hides the link button from a member with no password', function (): void {
    $this->actingAs(User::factory()->create(['password' => null]));

    Livewire::test('profile.manage-oauth-connections')
        ->assertDontSee('Link Discord account');
});

it('shows a flashed link status', function (): void {
    $this->actingAs(User::factory()->create());
    session()->flash(DiscordLinkService::STATUS, ['variant' => 'danger', 'message' => DiscordLinkService::ALREADY_LINKED_ELSEWHERE]);

    Livewire::test('profile.manage-oauth-connections')
        ->assertSee(DiscordLinkService::ALREADY_LINKED_ELSEWHERE);
});

it('opens the mismatch warning for a pending link', function (): void {
    $member = User::factory()->create(['email' => 'member@example.com']);
    $this->actingAs($member);
    resolve(DiscordLinkService::class)->storePending($member, pendingIdentity(), null);

    Livewire::test('profile.manage-oauth-connections')
        ->assertSet('confirmingDiscordLink', true)
        ->assertSee("Email addresses don't match")
        ->assertSee('other@example.com')
        ->assertSee('member@example.com');
});

it('links the pending Discord account when accepted', function (): void {
    Queue::fake();
    $member = User::factory()->create();
    $this->actingAs($member);
    resolve(DiscordLinkService::class)->storePending($member, pendingIdentity(), null);

    Livewire::test('profile.manage-oauth-connections')
        ->call('linkDiscordAnyway')
        ->assertSet('confirmingDiscordLink', false)
        ->assertSee(DiscordLinkService::LINKED);

    expect(OAuthConnection::query()->where('user_id', $member->id)->where('provider', 'discord')->where('provider_id', '123456')->exists())->toBeTrue()
        ->and(session()->has(DiscordLinkService::PENDING))->toBeFalse();
    Queue::assertNothingPushed();
});

it('returns to the page the link started from when accepted', function (): void {
    $member = User::factory()->create();
    $mod = Mod::factory()->create();
    $this->actingAs($member);
    resolve(DiscordLinkService::class)->storePending($member, pendingIdentity(), $mod->detail_url);

    Livewire::test('profile.manage-oauth-connections')
        ->call('linkDiscordAnyway')
        ->assertRedirect($mod->detail_url);

    expect($member->oAuthConnections()->where('provider', 'discord')->exists())->toBeTrue();
});

it('discards the pending link on cancel', function (): void {
    $member = User::factory()->create();
    $this->actingAs($member);
    resolve(DiscordLinkService::class)->storePending($member, pendingIdentity(), null);

    Livewire::test('profile.manage-oauth-connections')
        ->call('cancelDiscordLink')
        ->assertSet('confirmingDiscordLink', false);

    expect($member->oAuthConnections()->exists())->toBeFalse()
        ->and(session()->has(DiscordLinkService::PENDING))->toBeFalse();
});

it('refuses an expired pending link', function (): void {
    $member = User::factory()->create();
    $this->actingAs($member);
    resolve(DiscordLinkService::class)->storePending($member, pendingIdentity(), null);

    $component = Livewire::test('profile.manage-oauth-connections');

    $this->travel(601)->seconds();

    $component->call('linkDiscordAnyway')
        ->assertSee(DiscordLinkService::EXPIRED);

    expect($member->oAuthConnections()->exists())->toBeFalse();
});

it('ignores a pending link stored for another member', function (): void {
    $member = User::factory()->create();
    $other = User::factory()->create();
    $this->actingAs($member);
    resolve(DiscordLinkService::class)->storePending($other, pendingIdentity(), null);

    Livewire::test('profile.manage-oauth-connections')
        ->assertSet('confirmingDiscordLink', false);
});

it('reports when the Discord account was linked elsewhere meanwhile', function (): void {
    $member = User::factory()->create();
    $this->actingAs($member);
    resolve(DiscordLinkService::class)->storePending($member, pendingIdentity('111'), null);

    $component = Livewire::test('profile.manage-oauth-connections');

    discordUser(111);

    $component->call('linkDiscordAnyway')
        ->assertSee(DiscordLinkService::ALREADY_LINKED_ELSEWHERE);

    expect($member->oAuthConnections()->exists())->toBeFalse()
        ->and(session()->has(DiscordLinkService::PENDING))->toBeFalse();
});

it('cancels the pending link when the mismatch modal is dismissed', function (): void {
    $this->actingAs(User::factory()->create());

    Livewire::test('profile.manage-oauth-connections')
        ->assertSeeHtml('wire:close="cancelDiscordLink"');
});
