<?php

declare(strict_types=1);

use App\Actions\Staff\EditUserProfile;
use App\Enums\TrackingEventType;
use App\Exceptions\StaffActionException;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Notifications\StaffAccountActionNotification;
use App\Support\StaffActionLimiter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->staff = User::factory()->admin()->create();
    $this->target = User::factory()->create(['name' => 'OldName', 'about' => 'Old bio']);
});

it('edits the name and about and records both changes', function (): void {
    Notification::fake();

    resolve(EditUserProfile::class)->execute($this->staff, $this->target, 'NewName', 'New bio', 'Offensive bio', 'Message');

    expect($this->target->fresh())
        ->name->toBe('NewName')
        ->about->toBe('New bio');

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::USER_PROFILE_EDIT->value)->sole();

    expect($event->is_moderation_action)->toBeTrue()
        ->and($event->reason)->toBe('Offensive bio')
        ->and($event->event_data['changes'])->toEqual([
            'name' => ['old' => 'OldName', 'new' => 'NewName'],
            'about' => ['old' => 'Old bio', 'new' => 'New bio'],
        ]);

    Notification::assertNotSentTo($this->target, StaffAccountActionNotification::class);
});

it('records only the fields that changed', function (): void {
    resolve(EditUserProfile::class)->execute($this->staff, $this->target, 'OldName', 'New bio', 'Offensive bio', 'Message');

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::USER_PROFILE_EDIT->value)->sole();

    expect($event->event_data['changes'])->toEqual([
        'about' => ['old' => 'Old bio', 'new' => 'New bio'],
    ]);
});

it('allows clearing the about', function (): void {
    resolve(EditUserProfile::class)->execute($this->staff, $this->target, 'OldName', '', 'Offensive bio', 'Message');

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::USER_PROFILE_EDIT->value)->sole();

    expect($this->target->fresh()->about)->toBeEmpty()
        ->and($event->event_data['changes'])->toEqual([
            'about' => ['old' => 'Old bio', 'new' => ''],
        ]);
});

it('renames a user whose existing about is over the current limit', function (): void {
    $legacyAbout = str_repeat('a', 600);
    $this->target->forceFill(['about' => $legacyAbout])->save();

    resolve(EditUserProfile::class)->execute($this->staff, $this->target, 'NewName', $legacyAbout, 'Offensive name', 'Message');

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::USER_PROFILE_EDIT->value)->sole();

    expect($this->target->fresh()->name)->toBe('NewName')
        ->and($event->event_data['changes'])->toEqual([
            'name' => ['old' => 'OldName', 'new' => 'NewName'],
        ]);
});

it('does not count stray whitespace around a stored name as a change', function (): void {
    $this->target->forceFill(['name' => 'OldName '])->save();

    resolve(EditUserProfile::class)->execute($this->staff, $this->target, 'OldName', 'New bio', 'Offensive bio', 'Message');

    $event = TrackingEvent::query()->where('event_name', TrackingEventType::USER_PROFILE_EDIT->value)->sole();

    expect($event->event_data['changes'])->toEqual([
        'about' => ['old' => 'Old bio', 'new' => 'New bio'],
    ]);
});

it('refuses an edit that changes nothing', function (): void {
    expect(fn () => resolve(EditUserProfile::class)->execute($this->staff, $this->target, 'OldName', '  Old bio  ', 'Reason', 'Message'))
        ->toThrow(StaffActionException::class, 'Nothing changed.')
        ->and(TrackingEvent::query()->where('event_name', TrackingEventType::USER_PROFILE_EDIT->value)->exists())->toBeFalse()
        ->and(RateLimiter::attempts(StaffActionLimiter::key($this->staff)))->toBe(0);
});

it('refuses once the staff rate limit is spent', function (): void {
    foreach (range(1, 30) as $ignored) {
        StaffActionLimiter::hit($this->staff);
    }

    expect(fn () => resolve(EditUserProfile::class)->execute($this->staff, $this->target, 'NewName', 'Old bio', 'Reason', 'Message'))
        ->toThrow(StaffActionException::class)
        ->and($this->target->fresh()->name)->toBe('OldName');
});

it('rejects a name another user has', function (): void {
    User::factory()->create(['name' => 'Taken']);

    resolve(EditUserProfile::class)->execute($this->staff, $this->target, 'Taken', 'Old bio', 'Reason', 'Message');
})->throws(ValidationException::class);

it('rejects a reserved name', function (): void {
    resolve(EditUserProfile::class)->execute($this->staff, $this->target, 'Moderator', 'Old bio', 'Reason', 'Message');
})->throws(ValidationException::class);

it('rejects an about over 500 characters', function (): void {
    resolve(EditUserProfile::class)->execute($this->staff, $this->target, 'OldName', str_repeat('a', 501), 'Reason', 'Message');
})->throws(ValidationException::class);

it('refuses a non-staff actor', function (): void {
    $actor = User::factory()->moderator()->create();

    resolve(EditUserProfile::class)->execute($actor, $this->target, 'NewName', 'Old bio', 'Reason', 'Message');
})->throws(AuthorizationException::class);

it('refuses acting on another staff member', function (): void {
    $target = User::factory()->admin()->create();

    resolve(EditUserProfile::class)->execute($this->staff, $target, 'NewName', 'Old bio', 'Reason', 'Message');
})->throws(AuthorizationException::class);
