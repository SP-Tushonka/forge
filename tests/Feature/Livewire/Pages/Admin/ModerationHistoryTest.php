<?php

declare(strict_types=1);

use App\Enums\TrackingEventType;
use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\Comment;
use App\Models\Mod;
use App\Models\ModList;
use App\Models\ModVersion;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Services\ModeratorChatService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->moderator = User::factory()->moderator()->create();
    $this->actingAs($this->moderator);
});

/**
 * @param  array<string, mixed>  $data
 * @param  array<string, mixed>  $overrides
 */
function historyEvent(TrackingEventType $type, ?Model $target, array $data = [], ?CarbonInterface $at = null, array $overrides = []): TrackingEvent
{
    return TrackingEvent::factory()->moderationAction()->create([
        'event_name' => $type->value,
        'event_data' => $data,
        'visitor_id' => auth()->id(),
        'visitable_type' => $target?->getMorphClass(),
        'visitable_id' => $target?->getKey(),
        'created_at' => $at ?? now(),
        ...$overrides,
    ]);
}

function historyFor(string $type, int $id): Testable
{
    return Livewire::test('pages::admin.moderation-history', ['type' => $type, 'id' => $id]);
}

it('is forbidden to regular users', function (): void {
    $mod = Mod::factory()->create();

    $this->actingAs(User::factory()->create())
        ->get(route('moderation-history', ['type' => 'mod', 'id' => $mod->id]))
        ->assertForbidden();
});

it('opens for moderators', function (): void {
    $mod = Mod::factory()->create();

    $this->get(route('moderation-history', ['type' => 'mod', 'id' => $mod->id]))
        ->assertOk()
        ->assertSeeInOrder(['Moderation History:', $mod->name]);
});

it('returns 404 for a missing target or an unknown type', function (): void {
    $this->get(route('moderation-history', ['type' => 'mod', 'id' => 999999]))->assertNotFound();
    $this->get('/moderation-history/comment/1')->assertNotFound();
});

it('opens the history of an unpublished, disabled mod', function (): void {
    $mod = Mod::factory()->create(['published_at' => null, 'disabled' => true]);

    $this->get(route('moderation-history', ['type' => 'mod', 'id' => $mod->id]))->assertOk();
});

it("shows a mod's own and version actions, newest first", function (): void {
    $mod = Mod::factory()->create();
    $version = ModVersion::factory()->create(['mod_id' => $mod->id]);
    $other = Mod::factory()->create();

    $modEvent = historyEvent(TrackingEventType::MOD_DISABLE, $mod, at: now()->subDays(2));
    $versionEvent = historyEvent(TrackingEventType::VERSION_DISABLE, $version, at: now()->subDay());
    historyEvent(TrackingEventType::MOD_DISABLE, $other);
    historyEvent(TrackingEventType::VERSION_DISABLE, ModVersion::factory()->create(['mod_id' => $other->id]));

    expect(historyFor('mod', $mod->id)->instance()->actions->pluck('id')->all())
        ->toBe([$versionEvent->id, $modEvent->id]);
});

it("shows an addon's own and version actions", function (): void {
    $addon = Addon::factory()->create();
    $version = AddonVersion::factory()->create(['addon_id' => $addon->id]);

    $addonEvent = historyEvent(TrackingEventType::ADDON_DISABLE, $addon, at: now()->subDays(2));
    $versionEvent = historyEvent(TrackingEventType::ADDON_VERSION_DISABLE, $version, at: now()->subDay());
    historyEvent(TrackingEventType::ADDON_DISABLE, Addon::factory()->create());

    expect(historyFor('addon', $addon->id)->instance()->actions->pluck('id')->all())
        ->toBe([$versionEvent->id, $addonEvent->id]);
});

it('leaves out rows that are not moderation actions', function (): void {
    $mod = Mod::factory()->create();

    historyEvent(TrackingEventType::MOD_EDIT, $mod, overrides: ['is_moderation_action' => false]);
    historyEvent(TrackingEventType::MOD_REPORT, $mod);

    expect(historyFor('mod', $mod->id)->instance()->actions->total())->toBe(0);
});

it('shows every action against a user and their content', function (): void {
    $user = User::factory()->create();
    $ownedMod = Mod::factory()->create(['owner_id' => $user->id]);
    $coOwnedMod = Mod::factory()->create();
    $coOwnedMod->addCollaborator($user);

    $ownedAddon = Addon::factory()->create(['owner_id' => $user->id]);
    $coOwnedAddon = Addon::factory()->create();
    $coOwnedAddon->addCollaborator($user);

    $comment = Comment::factory()->create(['user_id' => $user->id, 'deleted_at' => now()]);
    $list = ModList::factory()->create(['owner_id' => $user->id]);

    historyEvent(TrackingEventType::USER_BAN, $user);
    historyEvent(TrackingEventType::ISSUE_BAN, Mod::factory()->create(), ['banned_user_id' => $user->id]);
    historyEvent(TrackingEventType::IP_BAN, null, ['ip' => '203.0.113.9', 'user_id' => $user->id]);
    historyEvent(TrackingEventType::MOD_DISABLE, $ownedMod);
    historyEvent(TrackingEventType::MOD_DISABLE, $coOwnedMod);
    historyEvent(TrackingEventType::VERSION_DISABLE, ModVersion::factory()->create(['mod_id' => $ownedMod->id]));
    historyEvent(TrackingEventType::ADDON_DISABLE, $ownedAddon);
    historyEvent(TrackingEventType::ADDON_DISABLE, $coOwnedAddon);
    historyEvent(TrackingEventType::COMMENT_SOFT_DELETE, $comment);
    historyEvent(TrackingEventType::MOD_LIST_DISABLE, $list);
    historyEvent(TrackingEventType::MOD_DISABLE, Mod::factory()->create());

    expect(historyFor('user', $user->id)->instance()->actions->total())->toBe(10);
});

it('does not show actions the user performed on others', function (): void {
    $user = User::factory()->moderator()->create();

    historyEvent(TrackingEventType::MOD_DISABLE, Mod::factory()->create(), overrides: ['visitor_id' => $user->id]);

    expect(historyFor('user', $user->id)->instance()->actions->total())->toBe(0);
});

it('hides the chosen content type and keeps direct actions', function (string $key, Closure $makeTarget, TrackingEventType $type): void {
    $user = User::factory()->create();
    historyEvent($type, $makeTarget($user));
    $ban = historyEvent(TrackingEventType::USER_BAN, $user);

    $actions = historyFor('user', $user->id)->set('hidden', [$key])->instance()->actions;

    expect($actions->total())->toBe(1)
        ->and($actions->first()->id)->toBe($ban->id);
})->with([
    'mods' => ['mods', fn (User $user): Mod => Mod::factory()->create(['owner_id' => $user->id]), TrackingEventType::MOD_DISABLE],
    'addons' => ['addons', fn (User $user): Addon => Addon::factory()->create(['owner_id' => $user->id]), TrackingEventType::ADDON_DISABLE],
    'comments' => ['comments', fn (User $user): Comment => Comment::factory()->create(['user_id' => $user->id]), TrackingEventType::COMMENT_SOFT_DELETE],
    'lists' => ['lists', fn (User $user): ModList => ModList::factory()->create(['owner_id' => $user->id]), TrackingEventType::MOD_LIST_DISABLE],
]);

it('returns to the first page when the hide filter changes', function (): void {
    $user = User::factory()->create();
    foreach (range(1, 26) as $i) {
        historyEvent(TrackingEventType::USER_BAN, $user, at: now()->subMinutes($i));
    }

    $component = historyFor('user', $user->id)
        ->call('gotoPage', 2, 'history-page')
        ->set('hidden', ['comments']);

    expect($component->instance()->actions->currentPage())->toBe(1);
});

it('ignores unknown hide values', function (): void {
    $user = User::factory()->create();
    historyEvent(TrackingEventType::MOD_DISABLE, Mod::factory()->create(['owner_id' => $user->id]));
    historyEvent(TrackingEventType::USER_BAN, $user);

    $component = historyFor('user', $user->id)->set('hidden', ['bogus'])->assertHasNoErrors();

    expect($component->instance()->actions->total())->toBe(2);
});

it('shows the hide filter only on user history', function (): void {
    historyFor('user', User::factory()->create()->id)->assertSeeHtml('data-test="history-hide-filter"');
    historyFor('mod', Mod::factory()->create()->id)->assertDontSeeHtml('data-test="history-hide-filter"');
});

it('shows the empty state', function (): void {
    historyFor('mod', Mod::factory()->create()->id)->assertSee('No moderation actions for this mod.');
});

it("links a row to each recipient's chat", function (): void {
    $mod = Mod::factory()->create();
    $coAuthor = User::factory()->create();
    $mod->addCollaborator($coAuthor);
    $event = historyEvent(TrackingEventType::MOD_DISABLE, $mod);

    $messages = resolve(ModeratorChatService::class)->postActionEntry($event, $mod, 'msg');
    expect($messages)->toHaveCount(2);

    $component = historyFor('mod', $mod->id);

    foreach ($messages as $message) {
        $chat = $message->conversation;
        $component->assertSeeHtml('href="'.route('moderator-chat', $chat->hash_id).'"')
            ->assertSee('Chat with '.$chat->moderatorChatUser()->name);
    }
});

it('shows no chat link on rows without chats', function (): void {
    $mod = Mod::factory()->create();
    historyEvent(TrackingEventType::MOD_DISABLE, $mod);

    historyFor('mod', $mod->id)->assertDontSee('Chat with');
});

it("credits an issue ban to the banned user, not the mod's owner", function (): void {
    $owner = User::factory()->create();
    $banned = User::factory()->create();
    $mod = Mod::factory()->create(['owner_id' => $owner->id]);

    historyEvent(TrackingEventType::ISSUE_BAN, $mod, ['banned_user_id' => $banned->id]);

    expect(historyFor('user', $owner->id)->instance()->actions->total())->toBe(0)
        ->and(historyFor('user', $banned->id)->instance()->actions->total())->toBe(1)
        ->and(historyFor('mod', $mod->id)->instance()->actions->total())->toBe(1);
});

it('credits a commenting ban to the banned user, not the owner', function (string $type, Closure $makeSubject, TrackingEventType $event): void {
    $owner = User::factory()->create();
    $banned = User::factory()->create();
    $subject = $makeSubject($owner);

    historyEvent($event, $subject, ['banned_user_id' => $banned->id]);

    expect(historyFor('user', $owner->id)->instance()->actions->total())->toBe(0)
        ->and(historyFor('user', $banned->id)->instance()->actions->total())->toBe(1)
        ->and(historyFor($type, $subject->id)->instance()->actions->total())->toBe(1);
})->with([
    'mod' => ['mod', fn (User $owner): Mod => Mod::factory()->create(['owner_id' => $owner->id])],
    'addon' => ['addon', fn (User $owner): Addon => Addon::factory()->create(['owner_id' => $owner->id])],
])->with([
    'ban' => [TrackingEventType::COMMENTING_BAN],
    'lift' => [TrackingEventType::COMMENTING_UNBAN],
]);
