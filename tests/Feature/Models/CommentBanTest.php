<?php

declare(strict_types=1);

use App\Models\Addon;
use App\Models\CommentBan;
use App\Models\Mod;
use App\Models\User;

it('treats an active ban as banned and an expired one as not', function (): void {
    $mod = Mod::factory()->create();
    $active = User::factory()->create();
    $expired = User::factory()->create();

    CommentBan::factory()->for($mod, 'bannable')->create(['user_id' => $active->id]);
    CommentBan::factory()->for($mod, 'bannable')->expired()->create(['user_id' => $expired->id]);

    expect($mod->isCommentBanned($active))->toBeTrue()
        ->and($mod->isCommentBanned($expired))->toBeFalse()
        ->and($mod->load('commentBans')->isCommentBanned($active))->toBeTrue()
        ->and($mod->isCommentBanned($expired))->toBeFalse();
});

it('does not leak a ban on a mod to its addons', function (): void {
    $addon = Addon::factory()->create();
    $user = User::factory()->create();

    CommentBan::factory()->for($addon->mod, 'bannable')->create(['user_id' => $user->id]);

    expect($addon->mod->isCommentBanned($user))->toBeTrue()
        ->and($addon->isCommentBanned($user))->toBeFalse();
});

it('removes a mod\'s comment bans when the mod is deleted', function (): void {
    $mod = Mod::factory()->create();
    CommentBan::factory()->for($mod, 'bannable')->create();

    $mod->delete();

    expect(CommentBan::query()->count())->toBe(0);
});

it('removes an addon\'s comment bans when the addon is deleted', function (): void {
    $addon = Addon::factory()->create();
    CommentBan::factory()->for($addon, 'bannable')->create();

    $addon->delete();

    expect(CommentBan::query()->count())->toBe(0);
});
