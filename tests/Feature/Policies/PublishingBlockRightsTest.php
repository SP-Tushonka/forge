<?php

declare(strict_types=1);

use App\Actions\Collaborators\AcceptCollaboratorInvitation;
use App\Enums\CollaboratorPermission;
use App\Enums\ModDiscordThreadStatus;
use App\Enums\PublishingBlockKind;
use App\Enums\StatsSubject;
use App\Exceptions\CollaboratorActionException;
use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\Collaborator;
use App\Models\CollaboratorInvitation;
use App\Models\Comment;
use App\Models\CommentBan;
use App\Models\Mod;
use App\Models\ModDiscordThread;
use App\Models\ModIssue;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\PublishingBlock;
use App\Models\User;
use App\Services\StatsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();
});

/**
 * Returns the user reloaded, because an instance keeps the blocks it has already read.
 */
function blockFromPublishing(User $user, PublishingBlockKind ...$kinds): User
{
    foreach ($kinds as $kind) {
        PublishingBlock::factory()->for($user)->create(['kind' => $kind]);
    }

    return $user->fresh();
}

function publishingSubject(PublishingBlockKind $kind, User $owner): Mod|Addon
{
    return $kind->model()::factory()->create(['owner_id' => $owner->id]);
}

/**
 * Gate arguments for everything a member can act on as the owner of a mod and its addons.
 *
 * @return array<string, mixed>
 */
function publishingTargets(User $owner): array
{
    $mod = Mod::factory()->addonsEnabled()->create(['owner_id' => $owner->id]);
    $version = ModVersion::factory()->for($mod)->create(['spt_version_constraint' => '~4.0.0']);
    $addon = Addon::factory()->for($mod)->create(['owner_id' => $owner->id]);

    return [
        'mods' => Mod::class,
        'mod' => $mod,
        'new version' => [ModVersion::class, $mod],
        'version' => $version,
        'new build' => [ModVersionBuild::class, $version],
        'build' => $version->builds()->sole(),
        'attached addon' => $addon,
        'detached addon' => Addon::factory()->for($mod)->detached()->create(['owner_id' => $owner->id]),
        'mod team' => [Collaborator::class, $mod],
        'mod comment bans' => [CommentBan::class, $mod],
        'new thread' => [ModDiscordThread::class, $mod],
        'thread' => ModDiscordThread::factory()->for($mod)->create(['status' => ModDiscordThreadStatus::Pending]),
        'new addon' => [Addon::class, $mod],
        'addon' => $addon,
        'new addon version' => [AddonVersion::class, $addon],
        'addon version' => AddonVersion::factory()->for($addon)->create(),
        'addon team' => [Collaborator::class, $addon],
        'addon comment bans' => [CommentBan::class, $addon],
    ];
}

it('takes every team right from a blocked owner', function (PublishingBlockKind $kind, CollaboratorPermission $permission): void {
    $owner = User::factory()->create();
    $subject = publishingSubject($kind, $owner);

    expect($subject->collaboratorCan($owner, $permission))->toBe($permission->appliesTo($subject))
        ->and($subject->collaboratorCan(blockFromPublishing($owner, $kind), $permission))->toBeFalse();
})->with(PublishingBlockKind::cases())->with(CollaboratorPermission::cases());

it('takes every team right from a blocked teammate', function (PublishingBlockKind $kind, CollaboratorPermission $permission): void {
    $subject = publishingSubject($kind, User::factory()->create());
    $member = User::factory()->create();
    $subject->addCollaborator($member, CollaboratorPermission::applicableTo($subject));

    expect($subject->collaboratorCan($member->fresh(), $permission))->toBe($permission->appliesTo($subject))
        ->and($subject->collaboratorCan(blockFromPublishing($member, $kind), $permission))->toBeFalse();
})->with(PublishingBlockKind::cases())->with(CollaboratorPermission::cases());

it('leaves the other kind alone', function (PublishingBlockKind $blocked, PublishingBlockKind $other): void {
    $owner = User::factory()->create();
    $subject = publishingSubject($other, $owner);
    $owner = blockFromPublishing($owner, $blocked);

    $lost = array_filter(
        CollaboratorPermission::applicableTo($subject),
        fn (CollaboratorPermission $permission): bool => ! $subject->collaboratorCan($owner, $permission),
    );

    expect($lost)->toBeEmpty()
        ->and($owner->isBlockedFromPublishing($other))->toBeFalse()
        ->and(resolve(StatsService::class)->accessibleIds(StatsSubject::from($other->value), $owner))->toBe([$subject->id]);
})->with([
    'mod block' => [PublishingBlockKind::Mod, PublishingBlockKind::Addon],
    'addon block' => [PublishingBlockKind::Addon, PublishingBlockKind::Mod],
]);

it('refuses a blocked member these abilities', function (PublishingBlockKind $kind, string $ability, string $target): void {
    $user = User::factory()->withMfa()->create();
    $arguments = publishingTargets($user)[$target];

    expect(Gate::forUser($user->fresh())->allows($ability, $arguments))->toBeTrue()
        ->and(Gate::forUser(blockFromPublishing($user, $kind))->allows($ability, $arguments))->toBeFalse();
})->with([
    'create a mod' => [PublishingBlockKind::Mod, 'create', 'mods'],
    'edit a mod' => [PublishingBlockKind::Mod, 'update', 'mod'],
    'publish a mod' => [PublishingBlockKind::Mod, 'publish', 'mod'],
    'unpublish a mod' => [PublishingBlockKind::Mod, 'unpublish', 'mod'],
    'view mod stats' => [PublishingBlockKind::Mod, 'viewStats', 'mod'],
    'create a mod version' => [PublishingBlockKind::Mod, 'create', 'new version'],
    'edit a mod version' => [PublishingBlockKind::Mod, 'update', 'version'],
    'publish a mod version' => [PublishingBlockKind::Mod, 'publish', 'version'],
    'verify a mod version' => [PublishingBlockKind::Mod, 'submitVerification', 'version'],
    'create a build' => [PublishingBlockKind::Mod, 'create', 'new build'],
    'edit a build' => [PublishingBlockKind::Mod, 'update', 'build'],
    'attach an addon' => [PublishingBlockKind::Mod, 'attach', 'detached addon'],
    'detach an addon' => [PublishingBlockKind::Mod, 'detach', 'attached addon'],
    'manage a mod team' => [PublishingBlockKind::Mod, 'manageTeam', 'mod team'],
    'ban from mod comments' => [PublishingBlockKind::Mod, 'manage', 'mod comment bans'],
    'request a Discord thread' => [PublishingBlockKind::Mod, 'request', 'new thread'],
    'withdraw a Discord thread' => [PublishingBlockKind::Mod, 'withdraw', 'thread'],
    'create an addon' => [PublishingBlockKind::Addon, 'create', 'new addon'],
    'edit an addon' => [PublishingBlockKind::Addon, 'update', 'addon'],
    'publish an addon' => [PublishingBlockKind::Addon, 'publish', 'addon'],
    'unpublish an addon' => [PublishingBlockKind::Addon, 'unpublish', 'addon'],
    'view addon stats' => [PublishingBlockKind::Addon, 'viewStats', 'addon'],
    'create an addon version' => [PublishingBlockKind::Addon, 'create', 'new addon version'],
    'edit an addon version' => [PublishingBlockKind::Addon, 'update', 'addon version'],
    'publish an addon version' => [PublishingBlockKind::Addon, 'publish', 'addon version'],
    'verify an addon version' => [PublishingBlockKind::Addon, 'submitVerification', 'addon version'],
    'manage an addon team' => [PublishingBlockKind::Addon, 'manageTeam', 'addon team'],
    'ban from addon comments' => [PublishingBlockKind::Addon, 'manage', 'addon comment bans'],
]);

it('tells a blocked member why they cannot create', function (): void {
    $mod = Mod::factory()->addonsEnabled()->create();
    $user = blockFromPublishing(User::factory()->create(), PublishingBlockKind::Mod, PublishingBlockKind::Addon);

    expect(Gate::forUser($user)->inspect('create', Mod::class)->message())
        ->toBe("You're blocked from mods. Your Moderator chat has the details.")
        ->and(Gate::forUser($user)->inspect('create', [Addon::class, $mod])->message())
        ->toBe("You're blocked from addons. Your Moderator chat has the details.");
});

it("keeps a teammate's rights on a blocked owner's mod", function (): void {
    $owner = User::factory()->create();
    $mod = Mod::factory()->create(['owner_id' => $owner->id]);
    $member = User::factory()->withMfa()->create();
    $mod->addCollaborator($member);
    blockFromPublishing($owner, PublishingBlockKind::Mod);

    expect(Gate::forUser($member)->allows('create', [ModVersion::class, $mod]))->toBeTrue()
        ->and(Gate::forUser($member)->allows('update', $mod))->toBeTrue();
});

it('still lets a blocked owner view and delete', function (): void {
    $owner = User::factory()->create();
    $mod = Mod::factory()->unpublished()->create(['owner_id' => $owner->id]);
    $version = ModVersion::factory()->for($mod)->create(['published_at' => null]);
    // A version's last build cannot be deleted, so it needs a second one.
    $build = ModVersionBuild::factory()->for($version, 'modVersion')->create();
    $addon = Addon::factory()->unpublished()->create(['owner_id' => $owner->id]);
    $addonVersion = AddonVersion::factory()->for($addon)->create(['published_at' => null]);
    $owner = blockFromPublishing($owner, PublishingBlockKind::Mod, PublishingBlockKind::Addon);
    // PublishedScope hides unpublished parents from anyone but the signed-in owner, and the observers have already
    // loaded them as null on these instances.
    $this->actingAs($owner);
    [$version, $build, $addonVersion] = [$version->fresh(), $build->fresh(), $addonVersion->fresh()];
    $gate = Gate::forUser($owner);

    expect([
        $gate->allows('view', $mod),
        $gate->allows('view', $version),
        $gate->allows('view', $addon),
        $gate->allows('view', $addonVersion),
        $gate->allows('delete', $mod),
        $gate->allows('delete', $version),
        $gate->allows('delete', $build),
        $gate->allows('delete', $addon),
        $gate->allows('delete', $addonVersion),
    ])->each->toBeTrue();
});

it('still lets a blocked member comment and open issues', function (bool $ownMod): void {
    $user = User::factory()->create();
    $mod = modWithIssues($ownMod ? ['owner_id' => $user->id] : []);
    $comment = Comment::factory()->create(['commentable_id' => $mod->id, 'user_id' => $user->id]);
    $gate = Gate::forUser(blockFromPublishing($user, PublishingBlockKind::Mod, PublishingBlockKind::Addon));

    expect($gate->allows('create', [Comment::class, $mod]))->toBeTrue()
        ->and($gate->allows('update', $comment))->toBeTrue()
        ->and($gate->allows('delete', $comment))->toBeTrue()
        ->and($gate->allows('create', [ModIssue::class, $mod]))->toBeTrue();
})->with([
    'on their own mod' => true,
    "on someone else's mod" => false,
]);

it('still lets a blocked member see the team page and leave', function (): void {
    $mod = Mod::factory()->create();
    $member = User::factory()->create();
    $membership = $mod->addCollaborator($member);
    $gate = Gate::forUser(blockFromPublishing($member, PublishingBlockKind::Mod));

    expect($gate->allows('viewTeam', [Collaborator::class, $mod]))->toBeTrue()
        ->and($gate->allows('leave', [Collaborator::class, $membership]))->toBeTrue();
});

it('voids an invite sent by someone who is now blocked', function (): void {
    $owner = User::factory()->create();
    $mod = Mod::factory()->create(['owner_id' => $owner->id]);
    $invitee = User::factory()->create();
    $invitation = CollaboratorInvitation::factory()
        ->for($mod, 'authorable')
        ->for($invitee, 'user')
        ->create(['invited_by_id' => $owner->id]);
    blockFromPublishing($owner, PublishingBlockKind::Mod);

    expect(fn () => resolve(AcceptCollaboratorInvitation::class)->execute($invitation, $invitee))
        ->toThrow(CollaboratorActionException::class)
        ->and($mod->memberships()->count())->toBe(0)
        ->and($invitation->fresh())->toBeNull();
});

it('does not restrict a blocked member who holds a role', function (string $role): void {
    $user = User::factory()->withMfa()->{$role}()->create();
    $mod = Mod::factory()->create(['owner_id' => $user->id]);
    $user = blockFromPublishing($user, PublishingBlockKind::Mod);

    expect($user->isBlockedFromPublishing(PublishingBlockKind::Mod))->toBeFalse()
        ->and($mod->collaboratorCan($user, CollaboratorPermission::EditDetails))->toBeTrue()
        ->and(Gate::forUser($user)->allows('create', Mod::class))->toBeTrue()
        ->and(resolve(StatsService::class)->accessibleIds(StatsSubject::Mod, $user))->toBe([$mod->id])
        ->and($mod->collaboratorsWith(CollaboratorPermission::TriageIssues)->pluck('id')->all())->toBe([$user->id]);
})->with(['moderator', 'seniorModerator', 'admin']);

it('looks the block up once per request', function (): void {
    $owner = User::factory()->create();
    $mods = Mod::factory()->count(3)->create(['owner_id' => $owner->id]);
    $owner = $owner->fresh();
    $stranger = User::factory()->create();
    $blockQueries = function (User $user) use ($mods): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        foreach ($mods as $mod) {
            $mod->collaboratorCan($user, CollaboratorPermission::EditDetails);
        }
        DB::disableQueryLog();

        return collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains((string) $query['query'], 'publishing_blocks'))->count();
    };

    expect($blockQueries($owner))->toBe(1)
        ->and($blockQueries($stranger))->toBe(0);
});
