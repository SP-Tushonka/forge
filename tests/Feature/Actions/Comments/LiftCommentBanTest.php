<?php

declare(strict_types=1);

use App\Actions\Comments\LiftCommentBan;
use App\Enums\CollaboratorPermission;
use App\Enums\TrackingEventType;
use App\Models\Addon;
use App\Models\Comment;
use App\Models\CommentBan;
use App\Models\Mod;
use App\Models\TrackingEvent;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();

    $this->target = User::factory()->create();
});

dataset('comment ban lift subjects', [
    'mod' => fn (): Mod => Mod::factory()->create(),
    'addon' => fn (): Addon => Addon::factory()->create(),
]);

it('lifts a ban so the user can comment again, and tracks it against them', function (Mod|Addon $subject): void {
    $ban = CommentBan::factory()->for($subject, 'bannable')->create(['user_id' => $this->target->id]);
    $holder = User::factory()->create();
    $subject->addCollaborator($holder, [CollaboratorPermission::BanFromComments]);

    resolve(LiftCommentBan::class)->execute($ban, $holder, 'Sorted it out in DMs');

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::COMMENTING_UNBAN->value)->sole();

    expect(CommentBan::query()->exists())->toBeFalse()
        ->and(Gate::forUser($this->target)->allows('create', [Comment::class, $subject]))->toBeTrue()
        ->and($event->event_data['banned_user_id'])->toBe($this->target->id)
        ->and($event->visitable_type)->toBe($subject->getMorphClass())
        ->and($event->visitable_id)->toEqual($subject->id)
        ->and($event->is_moderation_action)->toBeFalse()
        ->and($event->reason)->toBeNull();
})->with('comment ban lift subjects');

it('refuses a member without Ban from commenting', function (): void {
    $mod = Mod::factory()->create();
    $ban = CommentBan::factory()->for($mod, 'bannable')->create(['user_id' => $this->target->id]);
    $member = User::factory()->create();
    $mod->addCollaborator($member, [CollaboratorPermission::ModerateComments, CollaboratorPermission::BanFromIssues]);

    expect(fn () => resolve(LiftCommentBan::class)->execute($ban, $member, null))->toThrow(AuthorizationException::class)
        ->and($mod->isCommentBanned($this->target))->toBeTrue()
        ->and(TrackingEvent::query()->where('event_name', TrackingEventType::COMMENTING_UNBAN->value)->exists())->toBeFalse();
});

it('flags a staff lift as moderation with the reason', function (): void {
    $addon = Addon::factory()->create();
    $ban = CommentBan::factory()->for($addon, 'bannable')->create(['user_id' => $this->target->id]);

    resolve(LiftCommentBan::class)->execute($ban, User::factory()->moderator()->create(), 'Appeal accepted');

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::COMMENTING_UNBAN->value)->sole();

    expect($addon->isCommentBanned($this->target))->toBeFalse()
        ->and($event->is_moderation_action)->toBeTrue()
        ->and($event->reason)->toBe('Appeal accepted');
});
