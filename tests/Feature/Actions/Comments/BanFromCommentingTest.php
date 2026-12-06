<?php

declare(strict_types=1);

use App\Actions\Comments\BanFromCommenting;
use App\Enums\CollaboratorPermission;
use App\Enums\TrackingEventType;
use App\Models\Addon;
use App\Models\CommentBan;
use App\Models\Mod;
use App\Models\TrackingEvent;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();

    $this->target = User::factory()->create();
});

dataset('comment ban action subjects', [
    'mod' => fn (): Mod => Mod::factory()->create(),
    'addon' => fn (): Addon => Addon::factory()->create(),
]);

it('refuses to ban team members and staff through the action', function (Mod|Addon $subject): void {
    $staff = User::factory()->admin()->create();
    $collaborator = User::factory()->create();
    $subject->addCollaborator($collaborator, []);

    $attempts = [
        'owner' => [$staff, $subject->owner],
        'collaborator without boxes' => [$staff, $collaborator],
        'moderator' => [$subject->owner, User::factory()->moderator()->create()],
        'admin' => [$subject->owner, User::factory()->admin()->create()],
        'self' => [$staff, $staff],
    ];

    foreach ($attempts as [$actor, $target]) {
        expect(fn () => resolve(BanFromCommenting::class)->execute($subject, $target, $actor, 'Reason', null))
            ->toThrow(AuthorizationException::class);
    }

    expect(CommentBan::query()->exists())->toBeFalse()
        ->and(TrackingEvent::query()->where('event_name', TrackingEventType::COMMENTING_BAN->value)->exists())->toBeFalse();
})->with('comment ban action subjects');

it('replaces the terms when banning someone already banned', function (): void {
    $mod = Mod::factory()->create();
    $holder = User::factory()->create();
    $mod->addCollaborator($holder, [CollaboratorPermission::BanFromComments]);
    $action = resolve(BanFromCommenting::class);

    $action->execute($mod, $this->target, $mod->owner, 'Spam', now()->addDays(7));
    $ban = $action->execute($mod, $this->target, $holder, 'Still spamming', null)->fresh();

    expect(CommentBan::query()->count())->toBe(1)
        ->and($ban->expires_at)->toBeNull()
        ->and($ban->reason)->toBe('Still spamming')
        ->and($ban->banned_by)->toBe($holder->id)
        ->and($mod->isCommentBanned($this->target))->toBeTrue()
        ->and(TrackingEvent::query()->where('event_name', TrackingEventType::COMMENTING_BAN->value)->count())->toBe(2);
});

it('flags staff bans as moderation with the reason', function (Mod|Addon $subject): void {
    $staff = User::factory()->moderator()->create();

    $ban = resolve(BanFromCommenting::class)->execute($subject, $this->target, $staff, 'Harassing the team', now()->addDays(30));

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::COMMENTING_BAN->value)->sole();

    expect($event->is_moderation_action)->toBeTrue()
        ->and($event->reason)->toBe('Harassing the team')
        ->and($event->event_data['banned_user_id'])->toBe($this->target->id)
        ->and($event->visitable_type)->toBe($subject->getMorphClass())
        ->and($event->visitable_id)->toEqual($subject->id)
        ->and($ban->reason)->toBe('Harassing the team')
        ->and($subject->isCommentBanned($this->target))->toBeTrue();
})->with('comment ban action subjects');

it('records a ban by the team, or by staff holding the box, as a plain event without the reason', function (): void {
    $mod = Mod::factory()->create();
    $staffHolder = User::factory()->moderator()->create();
    $mod->addCollaborator($staffHolder, [CollaboratorPermission::BanFromComments]);
    $otherTarget = User::factory()->create();

    resolve(BanFromCommenting::class)->execute($mod, $this->target, $mod->owner, 'Spam', null);
    resolve(BanFromCommenting::class)->execute($mod, $otherTarget, $staffHolder, 'More spam', null);

    $events = TrackingEvent::query()->where('event_name', TrackingEventType::COMMENTING_BAN->value)->get();

    expect($events->pluck('is_moderation_action')->all())->toBe([false, false])
        ->and($events->pluck('reason')->all())->toBe([null, null])
        ->and(CommentBan::query()->where('user_id', $this->target->id)->value('reason'))->toBe('Spam');
});

it('stops the banned user watching that subject\'s comments', function (Mod|Addon $subject): void {
    $elsewhere = Mod::factory()->create();
    $subject->subscribeUser($this->target);
    $elsewhere->subscribeUser($this->target);

    resolve(BanFromCommenting::class)->execute($subject, $this->target, $subject->owner, null, null);

    expect($subject->isUserSubscribed($this->target))->toBeFalse()
        ->and($elsewhere->isUserSubscribed($this->target))->toBeTrue();
})->with('comment ban action subjects');
