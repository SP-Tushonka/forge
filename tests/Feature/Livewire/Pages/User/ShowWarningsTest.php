<?php

declare(strict_types=1);

use App\Models\User;
use App\Models\UserWarning;

function warningsProfileUrl(User $user): string
{
    return route('user.show', ['userId' => $user->id, 'slug' => $user->slug]);
}

it('shows a member their active warnings without anything internal', function (): void {
    $member = User::factory()->create();
    $issuer = User::factory()->moderator()->create(['name' => 'IssuerName']);
    UserWarning::factory()->for($member)->create([
        'issued_by_id' => $issuer->id,
        'reason' => 'InternalNote',
        'user_message' => 'Please stop.',
    ]);
    UserWarning::factory()->expired()->for($member)->create(['user_message' => 'OldMessage']);

    $this->actingAs($member)->get(warningsProfileUrl($member))
        ->assertOk()
        ->assertSee('Please stop.')
        ->assertDontSee('InternalNote')
        ->assertDontSee('IssuerName')
        ->assertDontSee('OldMessage');
});

it('hides the card from a member with only expired warnings', function (): void {
    $member = User::factory()->create();
    UserWarning::factory()->expired()->for($member)->create();

    $this->actingAs($member)->get(warningsProfileUrl($member))
        ->assertOk()
        ->assertDontSee('data-test="warnings-card"', false);
});

it('hides warnings from other members', function (): void {
    $member = User::factory()->create();
    UserWarning::factory()->for($member)->create(['user_message' => 'Please stop.']);

    $this->actingAs(User::factory()->create())->get(warningsProfileUrl($member))
        ->assertOk()
        ->assertDontSee('Please stop.')
        ->assertDontSee('data-test="warnings-card"', false);
});

it('shows moderators everything, past warnings included', function (): void {
    $member = User::factory()->create();
    $issuer = User::factory()->moderator()->create(['name' => 'IssuerName']);
    $ban = $member->ban(['metas' => ['active_warnings' => 2]]);
    $ban->delete();
    UserWarning::factory()->for($member)->create([
        'issued_by_id' => $issuer->id,
        'reason' => 'InternalNote',
        'user_message' => 'Please stop.',
        'ban_id' => $ban->id,
    ]);
    UserWarning::factory()->expired()->for($member)->create(['reason' => 'ExpiredNote']);

    $this->actingAs(User::factory()->moderator()->create())->get(warningsProfileUrl($member))
        ->assertOk()
        ->assertSee('InternalNote')
        ->assertSee('IssuerName')
        ->assertSee('ExpiredNote')
        ->assertSee('Past warnings (1)')
        ->assertSee('Triggered 7-day ban');
});

it('shows a warned moderator the full view of their own warnings', function (): void {
    $moderator = User::factory()->moderator()->create();
    UserWarning::factory()->for($moderator)->create(['reason' => 'InternalNote']);

    $this->actingAs($moderator)->get(warningsProfileUrl($moderator))
        ->assertOk()
        ->assertSee('InternalNote');
});

it('survives a deleted issuer', function (): void {
    $member = User::factory()->create();
    $issuer = User::factory()->moderator()->create();
    UserWarning::factory()->for($member)->create(['issued_by_id' => $issuer->id]);
    $issuer->delete();

    $this->actingAs(User::factory()->moderator()->create())->get(warningsProfileUrl($member))
        ->assertOk()
        ->assertSee('Deleted user');
});

it('labels an automatic ban in the moderator ban callout', function (): void {
    $member = User::factory()->create();
    $member->ban(['metas' => ['active_warnings' => 2], 'expired_at' => now()->addDays(7)]);

    $this->actingAs(User::factory()->moderator()->create())->get(warningsProfileUrl($member))
        ->assertOk()
        ->assertSee('Automatic (warnings)');
});
