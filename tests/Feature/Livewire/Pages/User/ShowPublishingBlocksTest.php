<?php

declare(strict_types=1);

use App\Models\PublishingBlock;
use App\Models\User;

function publishingBlocksProfileUrl(User $user): string
{
    return route('user.show', ['userId' => $user->id, 'slug' => $user->slug]);
}

beforeEach(function (): void {
    $this->freezeSecond();
    $this->member = User::factory()->create();
    $this->issuer = User::factory()->admin()->create(['name' => 'IssuerName']);
});

it('shows staff the block items, and unblock once blocked', function (): void {
    $this->actingAs($this->issuer)->get(publishingBlocksProfileUrl($this->member))
        ->assertOk()
        ->assertSee('Block from Mods')
        ->assertSee('Block from Addons')
        ->assertDontSee('Unblock from')
        ->assertDontSeeHtml('data-test="publishing-blocks-card"');

    PublishingBlock::factory()->for($this->member)->create();

    $this->get(publishingBlocksProfileUrl($this->member))
        ->assertOk()
        ->assertSee('Unblock from Mods')
        ->assertSee('Block from Addons')
        ->assertDontSee('Unblock from Addons');
});

it('shows moderators the card but no menu items', function (): void {
    PublishingBlock::factory()->for($this->member)->create(['blocked_by_id' => $this->issuer->id, 'reason' => 'InternalNote']);

    $this->actingAs(User::factory()->moderator()->create())->get(publishingBlocksProfileUrl($this->member))
        ->assertOk()
        ->assertSeeHtml('data-test="publishing-blocks-card"')
        ->assertSee('Blocked from mods')
        ->assertSee('Since '.now()->format('M j, Y').', by IssuerName')
        ->assertSee('Reason: InternalNote')
        ->assertDontSee('Block from Mods')
        ->assertDontSee('Unblock from Mods')
        ->assertDontSee('Block from Addons');
});

it('shows staff unblock for a blocked member who became a moderator', function (): void {
    $promoted = User::factory()->moderator()->create();
    PublishingBlock::factory()->for($promoted)->create();

    $this->actingAs($this->issuer)->get(publishingBlocksProfileUrl($promoted))
        ->assertOk()
        ->assertSee('Unblock from Mods')
        ->assertDontSee('Block from Addons');
});

it('shows the member the date without the reason or the name', function (): void {
    PublishingBlock::factory()->for($this->member)->create(['blocked_by_id' => $this->issuer->id, 'reason' => 'InternalNote']);

    $this->actingAs($this->member)->get(publishingBlocksProfileUrl($this->member))
        ->assertOk()
        ->assertSee("You're blocked from mods")
        ->assertSeeInOrder(['Since '.now()->format('M j, Y').'.', 'Moderator chat', 'has the details.'])
        ->assertDontSee('InternalNote')
        ->assertDontSee('IssuerName');

    // The navigation links to the chat too, so the card's own link is checked on the card alone.
    $blocks = $this->member->publishingBlocks()->get(['id', 'user_id', 'kind', 'created_at']);

    $this->blade('<x-user.publishing-blocks-card :blocks="$blocks" />', ['blocks' => $blocks])
        ->assertSeeInOrder(['href="'.route('chat').'"', 'Moderator chat', 'has the details.'], false);
});

it('hides the card from other members and guests', function (): void {
    PublishingBlock::factory()->for($this->member)->create();

    $this->get(publishingBlocksProfileUrl($this->member))
        ->assertOk()
        ->assertDontSeeHtml('data-test="publishing-blocks-card"');

    $this->actingAs(User::factory()->create())->get(publishingBlocksProfileUrl($this->member))
        ->assertOk()
        ->assertDontSeeHtml('data-test="publishing-blocks-card"');
});

it('shows a deleted staff account as Deleted user', function (): void {
    PublishingBlock::factory()->for($this->member)->create(['blocked_by_id' => $this->issuer->id]);
    $this->issuer->delete();

    $this->actingAs(User::factory()->moderator()->create())->get(publishingBlocksProfileUrl($this->member))
        ->assertOk()
        ->assertSee('by Deleted user');
});
