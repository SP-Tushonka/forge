<?php

declare(strict_types=1);

use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\Comment;
use App\Models\Message;
use App\Models\Mod;
use App\Models\ModList;
use App\Models\ModVersion;
use App\Models\Report;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * A mod named Foo, owned by one user and co-authored by another.
 */
function contentActionMod(bool $disabled = false): Mod
{
    $mod = Mod::factory()->create(['name' => 'Foo', 'disabled' => $disabled]);
    $mod->additionalAuthors()->attach(User::factory()->create());

    return $mod;
}

/**
 * An addon named Bar, owned by one user and co-authored by another.
 */
function contentActionAddon(bool $disabled = false): Addon
{
    $addon = Addon::factory()->create(['name' => 'Bar', 'disabled' => $disabled]);
    $addon->additionalAuthors()->attach(User::factory()->create());

    return $addon;
}

/**
 * @return list<User>
 */
function contentActionAuthors(Mod|Addon $subject): array
{
    return [$subject->owner, ...$subject->additionalAuthors];
}

/**
 * @return array<string, mixed>
 */
function contentActionModProps(Mod $mod): array
{
    return [
        'modId' => $mod->id,
        'modName' => $mod->name,
        'modFeatured' => false,
        'modDisabled' => (bool) $mod->disabled,
        'modPublished' => true,
    ];
}

/**
 * @return array<string, mixed>
 */
function contentActionAddonProps(Addon $addon): array
{
    return [
        'addonId' => $addon->id,
        'addonName' => $addon->name,
        'addonDisabled' => (bool) $addon->disabled,
        'addonPublished' => true,
        'addonDetached' => false,
    ];
}

/**
 * @return array<string, mixed>
 */
function contentActionVersionProps(ModVersion|AddonVersion $version): array
{
    return [
        'versionId' => $version->id,
        ...($version instanceof ModVersion ? ['modId' => $version->mod_id] : ['addonId' => $version->addon_id]),
        'versionNumber' => $version->version,
        'versionDisabled' => (bool) $version->disabled,
        'versionPublished' => true,
    ];
}

/**
 * An action taken from one of the moderation menu components.
 *
 * @param  array<string, mixed>  $props
 * @param  Closure(): bool  $changed
 * @param  list<User>  $recipients
 * @return array<string, mixed>
 */
function contentActionComponent(string $component, array $props, string $method, Closure $changed, array $recipients, string $header): array
{
    return [
        'run' => fn (string $reason, string $message): Testable => Livewire::test($component, $props)
            ->set('moderationReason', $reason)
            ->set('moderationUserMessage', $message)
            ->call($method),
        'changed' => $changed,
        'recipients' => $recipients,
        'header' => $header,
        'reasonError' => 'moderationReason',
        'messageError' => 'moderationUserMessage',
    ];
}

/**
 * A delete the menu component hands to its parent page, which receives the fields as arguments.
 *
 * @param  array<string, mixed>  $params
 * @param  list<mixed>  $arguments
 * @param  Closure(): bool  $changed
 * @param  list<User>  $recipients
 * @return array<string, mixed>
 */
function contentActionParentCall(string $component, array $params, string $method, array $arguments, Closure $changed, array $recipients, string $header): array
{
    return [
        'run' => fn (string $reason, string $message): Testable => Livewire::test($component, $params)
            ->call($method, ...[...$arguments, $reason, $message]),
        'changed' => $changed,
        'recipients' => $recipients,
        'header' => $header,
        'reasonError' => 'reason',
        'messageError' => 'userMessage',
    ];
}

/**
 * @param  array<string, mixed>  $attributes
 * @param  Closure(Comment): bool  $changed
 * @return array<string, mixed>
 */
function contentActionComment(string $confirm, string $action, array $attributes, Closure $changed, string $title): array
{
    $mod = Mod::factory()->create(['name' => 'Foo']);
    $comment = Comment::factory()->create([...$attributes, 'commentable_type' => Mod::class, 'commentable_id' => $mod->id]);

    return [
        'run' => fn (string $reason, string $message): Testable => Livewire::test('comment-component', ['commentable' => $mod])
            ->call($confirm, $comment->id)
            ->set('moderationReason', $reason)
            ->set('moderationUserMessage', $message)
            ->call($action),
        'changed' => fn (): bool => $changed($comment),
        'recipients' => [$comment->user],
        'header' => sprintf('**%s:** Comment on Foo', $title),
        'reasonError' => 'moderationReason',
        'messageError' => 'moderationUserMessage',
    ];
}

/**
 * @param  Closure(): bool  $changed
 * @param  list<User>  $recipients
 * @return array<string, mixed>
 */
function contentActionReport(Model $reportable, string $action, Closure $changed, array $recipients, string $header): array
{
    $report = Report::factory()->create([
        'reportable_type' => $reportable->getMorphClass(),
        'reportable_id' => $reportable->getKey(),
    ]);

    return [
        'run' => fn (string $reason, string $message): Testable => Livewire::test('pages::admin.report-centre')
            ->call('openActionModal', $report->id, $action)
            ->set('actionNote', $reason)
            ->set('actionUserMessage', $message)
            ->call('executeAction'),
        'changed' => $changed,
        'recipients' => $recipients,
        'header' => $header,
        'reasonError' => 'actionNote',
        'messageError' => 'actionUserMessage',
    ];
}

/**
 * The content of every Moderator chat entry the user received.
 *
 * @return list<string>
 */
function contentActionEntriesFor(User $user): array
{
    return Message::query()->get()
        ->filter(fn (Message $message): bool => $message->conversation->moderatorChatUser()?->id === $user->id)
        ->pluck('content')
        ->values()
        ->all();
}

$contentActions = [
    'mod disable' => function (): array {
        $mod = contentActionMod();

        return contentActionComponent('mod.action', contentActionModProps($mod), 'disable', fn (): bool => $mod->fresh()->disabled, contentActionAuthors($mod), '**Mod disabled:** Foo');
    },
    'mod enable' => function (): array {
        $mod = contentActionMod(disabled: true);

        return contentActionComponent('mod.action', contentActionModProps($mod), 'enable', fn (): bool => ! $mod->fresh()->disabled, contentActionAuthors($mod), '**Mod re-enabled:** Foo');
    },
    'mod delete' => function (): array {
        $mod = contentActionMod();

        return contentActionParentCall('pages::homepage', [], 'deleteMod', [$mod->id, ''], fn (): bool => $mod->fresh() === null, contentActionAuthors($mod), '**Mod deleted:** Foo');
    },
    'addon disable' => function (): array {
        $addon = contentActionAddon();

        return contentActionComponent('addon.action', contentActionAddonProps($addon), 'disable', fn (): bool => $addon->fresh()->disabled, contentActionAuthors($addon), '**Addon disabled:** Bar');
    },
    'addon enable' => function (): array {
        $addon = contentActionAddon(disabled: true);

        return contentActionComponent('addon.action', contentActionAddonProps($addon), 'enable', fn (): bool => ! $addon->fresh()->disabled, contentActionAuthors($addon), '**Addon re-enabled:** Bar');
    },
    'addon delete' => function (): array {
        $addon = contentActionAddon();

        return contentActionParentCall('pages::mod.show', ['modId' => $addon->mod_id, 'slug' => $addon->mod->slug], 'deleteAddon', [$addon->id, ''], fn (): bool => $addon->fresh() === null, contentActionAuthors($addon), '**Addon deleted:** Bar');
    },
    'mod version disable' => function (): array {
        $mod = contentActionMod();
        $version = ModVersion::factory()->for($mod)->create(['version' => '1.2.3', 'disabled' => false]);

        return contentActionComponent('mod.version-action', contentActionVersionProps($version), 'disable', fn (): bool => $version->fresh()->disabled, contentActionAuthors($mod), '**Mod version disabled:** Foo v1.2.3');
    },
    'mod version enable' => function (): array {
        $mod = contentActionMod();
        $version = ModVersion::factory()->for($mod)->create(['version' => '1.2.3', 'disabled' => true]);

        return contentActionComponent('mod.version-action', contentActionVersionProps($version), 'enable', fn (): bool => ! $version->fresh()->disabled, contentActionAuthors($mod), '**Mod version re-enabled:** Foo v1.2.3');
    },
    'mod version delete' => function (): array {
        $mod = contentActionMod();
        $version = ModVersion::factory()->for($mod)->create(['version' => '1.2.3']);

        return contentActionParentCall('admin.staff-tools.mod-tool', ['modId' => $mod->id], 'deleteModVersion', [$version->id], fn (): bool => $version->fresh() === null, contentActionAuthors($mod), '**Mod version deleted:** Foo v1.2.3');
    },
    'addon version disable' => function (): array {
        $addon = contentActionAddon();
        $version = AddonVersion::factory()->for($addon)->create(['version' => '1.2.3', 'disabled' => false]);

        return contentActionComponent('addon.version-action', contentActionVersionProps($version), 'disable', fn (): bool => $version->fresh()->disabled, contentActionAuthors($addon), '**Addon version disabled:** Bar v1.2.3');
    },
    'addon version enable' => function (): array {
        $addon = contentActionAddon();
        $version = AddonVersion::factory()->for($addon)->create(['version' => '1.2.3', 'disabled' => true]);

        return contentActionComponent('addon.version-action', contentActionVersionProps($version), 'enable', fn (): bool => ! $version->fresh()->disabled, contentActionAuthors($addon), '**Addon version re-enabled:** Bar v1.2.3');
    },
    'addon version delete' => function (): array {
        $addon = contentActionAddon();
        $version = AddonVersion::factory()->for($addon)->create(['version' => '1.2.3']);

        return contentActionParentCall('pages::addon.show', ['addonId' => $addon->id, 'slug' => $addon->slug], 'deleteAddonVersion', [$version->id], fn (): bool => $version->fresh() === null, contentActionAuthors($addon), '**Addon version deleted:** Bar v1.2.3');
    },
    'comment soft delete' => fn (): array => contentActionComment('confirmSoftDeleteComment', 'softDeleteComment', [], fn (Comment $comment): bool => $comment->fresh()->isDeleted(), 'Comment removed'),
    'comment restore' => fn (): array => contentActionComment('confirmRestoreComment', 'restoreComment', ['deleted_at' => now()->subMinute()], fn (Comment $comment): bool => ! $comment->fresh()->isDeleted(), 'Comment restored'),
    'comment hard delete' => fn (): array => contentActionComment('confirmHardDeleteComment', 'hardDeleteComment', [], fn (Comment $comment): bool => $comment->fresh() === null, 'Comment permanently removed'),
    'comment mark spam' => fn (): array => contentActionComment('confirmMarkAsSpam', 'markCommentAsSpam', [], fn (Comment $comment): bool => $comment->fresh()->isSpam(), 'Comment marked as spam'),
    'report mod disable' => function (): array {
        $mod = contentActionMod();

        return contentActionReport($mod, 'disable_mod', fn (): bool => $mod->fresh()->disabled, contentActionAuthors($mod), '**Mod disabled:** Foo');
    },
    'report addon enable' => function (): array {
        $addon = contentActionAddon(disabled: true);

        return contentActionReport($addon, 'enable_addon', fn (): bool => ! $addon->fresh()->disabled, contentActionAuthors($addon), '**Addon re-enabled:** Bar');
    },
    'report list delete' => function (): array {
        $list = ModList::factory()->public()->create(['title' => 'Starter Pack']);

        return contentActionReport($list, 'delete_mod_list', fn (): bool => $list->fresh() === null, [$list->owner], '**List deleted:** Starter Pack');
    },
    'report comment delete' => function (): array {
        $comment = Comment::factory()->create(['commentable_type' => Mod::class, 'commentable_id' => Mod::factory()->create(['name' => 'Foo'])->id]);

        return contentActionReport($comment, 'delete_comment', fn (): bool => $comment->fresh()->isDeleted(), [$comment->user], '**Comment removed:** Comment on Foo');
    },
];

it('staff without a user message are rejected and nothing changes', function (array $scenario): void {
    $this->actingAs(User::factory()->admin()->create());

    $scenario['run']('Breaks rule 3.', '   ')
        ->assertHasErrors([$scenario['messageError'] => 'required']);

    expect($scenario['changed']())->toBeFalse()
        ->and(Message::query()->exists())->toBeFalse();
})->with($contentActions);

it("staff with reason and message change it and post to every author's chat", function (array $scenario): void {
    $this->actingAs(User::factory()->admin()->create());

    $scenario['run']('Breaks rule 3.', 'Please fix the readme.')->assertHasNoErrors();

    expect($scenario['changed']())->toBeTrue()
        ->and(Message::query()->count())->toBe(count($scenario['recipients']));

    foreach ($scenario['recipients'] as $recipient) {
        expect(contentActionEntriesFor($recipient))->toBe([$scenario['header']."\n\nPlease fix the readme."]);
    }
})->with($contentActions);

it('the reason is now required where it was optional', function (array $scenario): void {
    $this->actingAs(User::factory()->admin()->create());

    $scenario['run']('', 'Please fix the readme.')
        ->assertHasErrors([$scenario['reasonError'] => 'required']);

    expect($scenario['changed']())->toBeFalse()
        ->and(Message::query()->exists())->toBeFalse();
})->with(Arr::only($contentActions, [
    'mod version disable',
    'mod version enable',
    'mod version delete',
    'addon version disable',
    'addon version enable',
    'addon version delete',
    'comment mark spam',
]));

it('owners acting on their own content need neither field and post nothing', function (Closure $act): void {
    expect($act())->toBeTrue()
        ->and(Message::query()->exists())->toBeFalse();
})->with([
    'mod disable' => function (): bool {
        $admin = User::factory()->admin()->create();
        $mod = Mod::factory()->create(['owner_id' => $admin->id, 'disabled' => false]);
        $mod->additionalAuthors()->attach(User::factory()->create());

        Livewire::actingAs($admin)
            ->test('mod.action', contentActionModProps($mod))
            ->assertDontSee('Sent to the user as a message from Moderator.')
            ->call('disable')
            ->assertHasNoErrors();

        return $mod->fresh()->disabled;
    },
    'comment soft delete' => function (): bool {
        $comment = Comment::factory()->create(['created_at' => now()->subHour()]);

        Livewire::actingAs($comment->user)
            ->test('comment-component', ['commentable' => $comment->commentable])
            ->call('confirmDeleteComment', $comment->id)
            ->call('deleteComment')
            ->assertHasNoErrors();

        return $comment->fresh()->isDeleted();
    },
]);

it('staff acting on their own comment send it to nobody', function (): void {
    $admin = User::factory()->admin()->create();
    $comment = Comment::factory()->create(['user_id' => $admin->id]);

    Livewire::actingAs($admin)
        ->test('comment-component', ['commentable' => $comment->commentable])
        ->call('confirmSoftDeleteComment', $comment->id)
        ->assertDontSee('Sent to the user as a message from Moderator.')
        ->set('moderationReason', 'Duplicate post.')
        ->call('softDeleteComment')
        ->assertHasNoErrors();

    expect($comment->fresh()->isDeleted())->toBeTrue()
        ->and(Message::query()->exists())->toBeFalse();
});

it("a mod comment's entry names the mod", function (): void {
    $mod = Mod::factory()->create(['name' => 'Foo']);
    $comment = Comment::factory()->create(['commentable_type' => Mod::class, 'commentable_id' => $mod->id]);

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('comment-component', ['commentable' => $mod])
        ->call('confirmSoftDeleteComment', $comment->id)
        ->set('moderationReason', 'Off topic.')
        ->set('moderationUserMessage', 'Please stay on topic.')
        ->call('softDeleteComment')
        ->assertHasNoErrors();

    expect(contentActionEntriesFor($comment->user))->toBe(["**Comment removed:** Comment on Foo\n\nPlease stay on topic."]);
});

it('content with no authors shows no message field and posts nothing', function (): void {
    $mod = Mod::factory()->create(['owner_id' => null, 'disabled' => false]);

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('mod.action', contentActionModProps($mod))
        ->assertSee('Enter reason for this action...')
        ->assertDontSee('Sent to the user as a message from Moderator.')
        ->set('moderationReason', 'Abandoned upload.')
        ->call('disable')
        ->assertHasNoErrors();

    expect($mod->fresh()->disabled)->toBeTrue()
        ->and(Message::query()->exists())->toBeFalse();
});

it('a deleted subject still names the item', function (): void {
    $mod = contentActionMod();
    $authors = contentActionAuthors($mod);

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('pages::homepage')
        ->call('deleteMod', $mod->id, '', 'Malware in the archive.', 'Your mod was removed.')
        ->assertHasNoErrors();

    expect($mod->fresh())->toBeNull();

    foreach ($authors as $author) {
        expect(contentActionEntriesFor($author))->toBe(["**Mod deleted:** Foo\n\nYour mod was removed."]);
    }
});

it('the Report Centre reports a missing reason and user message together', function (): void {
    $mod = contentActionMod();
    $report = Report::factory()->create(['reportable_type' => $mod->getMorphClass(), 'reportable_id' => $mod->id]);

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('pages::admin.report-centre')
        ->call('openActionModal', $report->id, 'disable_mod')
        ->call('executeAction')
        ->assertHasErrors(['actionNote' => 'required', 'actionUserMessage' => 'required']);

    expect($mod->fresh()->disabled)->toBeFalse()
        ->and(Message::query()->exists())->toBeFalse();
});

it('Report Centre bans show no message field', function (): void {
    $mod = contentActionMod();
    $report = Report::factory()->create(['reportable_type' => $mod->getMorphClass(), 'reportable_id' => $mod->id]);

    $page = Livewire::actingAs(User::factory()->admin()->create())
        ->test('pages::admin.report-centre')
        ->call('openActionModal', $report->id, 'disable_mod')
        ->assertSee('Sent to the user as a message from Moderator.');

    $page->call('openActionModal', $report->id, 'ban_user')
        ->assertDontSee('Sent to the user as a message from Moderator.')
        ->set('actionNote', 'Repeated spam.')
        ->call('executeAction')
        ->assertHasNoErrors();

    expect($mod->owner->fresh()->isBanned())->toBeTrue()
        ->and(Message::query()->exists())->toBeFalse();
});
