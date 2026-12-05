<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Models\Addon;
use App\Models\CommentBan;
use App\Models\Mod;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();
});

dataset('comment ban policy subjects', [
    'mod' => fn (): Mod => Mod::factory()->create(),
    'addon' => fn (): Addon => Addon::factory()->create(),
]);

it('lets a member with Ban from commenting ban, and one without it cannot', function (Mod|Addon $subject, string $ability): void {
    $arguments = $ability === 'ban' ? [CommentBan::class, $subject, User::factory()->create()] : [CommentBan::class, $subject];

    expect(rolesAllowed(collaboratorRoles($subject, CollaboratorPermission::BanFromComments), $ability, $arguments))->toBe([
        'owner' => true, 'holder' => true, 'member' => false, 'invitee' => false,
        'stranger' => false, 'moderator' => true, 'admin' => true,
    ]);
})->with('comment ban policy subjects')->with(['ban', 'manage']);

it('protects every member, whatever their boxes, and staff from a comment ban, but not a pending invitee', function (Mod|Addon $subject): void {
    $roles = collaboratorRoles($subject, CollaboratorPermission::PinComments);
    $actor = User::factory()->admin()->create();

    expect(array_map(fn (User $target): bool => Gate::forUser($actor)->allows('ban', [CommentBan::class, $subject, $target]), $roles))->toBe([
        'owner' => false, 'holder' => false, 'member' => false, 'invitee' => true,
        'stranger' => true, 'moderator' => false, 'admin' => false,
    ])->and(Gate::forUser($actor)->allows('ban', [CommentBan::class, $subject, $actor]))->toBeFalse();
})->with('comment ban policy subjects');

it('refuses an actor whose email is not verified', function (Mod|Addon $subject): void {
    $actor = User::factory()->unverified()->moderator()->create();

    expect(Gate::forUser($actor)->allows('ban', [CommentBan::class, $subject, User::factory()->create()]))->toBeFalse()
        ->and(Gate::forUser($actor)->allows('manage', [CommentBan::class, $subject]))->toBeFalse();
})->with('comment ban policy subjects');
