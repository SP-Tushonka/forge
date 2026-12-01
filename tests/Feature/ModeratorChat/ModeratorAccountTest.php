<?php

declare(strict_types=1);

use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Livewire\Livewire;

it('moderatorAccount creates one hidden user and returns the same one after', function (): void {
    $first = User::moderatorAccount();
    $second = User::moderatorAccount();

    expect($second->id)->toBe($first->id)
        ->and(DB::table('users')->where('system_key', 'moderator')->count())->toBe(1)
        ->and($first->name)->toBe('Moderator')
        ->and($first->email)->toBe('moderator@system.invalid')
        ->and($first->password)->toBeNull()
        ->and($first->isModeratorAccount())->toBeTrue();
});

it('moderatorAccount finds the existing account without attempting an insert', function (): void {
    $first = User::moderatorAccount();

    // A failed INSERT never reaches DB::listen, so count Eloquent's creating event, which fires on every attempt.
    $insertAttempts = 0;
    User::creating(function () use (&$insertAttempts): void {
        $insertAttempts++;
    });

    $second = User::moderatorAccount();

    expect($second->id)->toBe($first->id)
        ->and($insertAttempts)->toBe(0);
});

it('a user loaded without system_key is not the moderator account under strict mode', function (): void {
    expect(Model::preventsAccessingMissingAttributes())->toBeTrue();

    $user = User::query()->select(['id', 'name'])->findOrFail(User::factory()->create()->id);

    expect($user->isModeratorAccount())->toBeFalse();
});

it('the moderator account is invisible to user queries', function (): void {
    User::factory()->create();
    $m = User::moderatorAccount();

    expect(User::query()->find($m->id))->toBeNull()
        ->and(User::query()->count())->toBe(1);
});

it('user management never lists it', function (): void {
    User::moderatorAccount();
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test('pages::admin.user-management')
        ->set('search', 'Moderator')
        ->assertDontSee('moderator@system.invalid');
});

it('its profile route 404s', function (): void {
    $m = User::moderatorAccount();

    $this->get(route('user.show', ['userId' => $m->id, 'slug' => $m->slug]))->assertNotFound();
});

it('it is not searchable', function (): void {
    expect(User::moderatorAccount()->shouldBeSearchable())->toBeFalse();
});

it('its avatar is the shield image', function (): void {
    expect(User::moderatorAccount()->profile_photo_url)->toEndWith('images/moderator-avatar.svg');
});

it('it has no mail route', function (): void {
    expect(User::moderatorAccount()->routeNotificationForMail())->toBeNull();
});

it('nobody can block it', function (): void {
    $m = User::moderatorAccount();
    $user = User::factory()->create();

    expect(Gate::forUser($user)->inspect('block', $m)->denied())->toBeTrue();
});

it('registration refuses reserved names', function (string $name): void {
    $this->post('/register', [
        'name' => $name,
        'email' => 'someone@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'timezone' => 'America/New_York',
        'terms' => true,
    ])->assertSessionHasErrors('name');

    $this->assertGuest();
})->with(['Moderator', 'moderator', ' MODERATOR ']);

it('a profile rename refuses reserved names', function (): void {
    Queue::fake();
    $user = User::factory()->create();

    expect(fn () => resolve(UpdateUserProfileInformation::class)->update($user, [
        'name' => 'moderator',
        'email' => $user->email,
        'timezone' => 'America/New_York',
    ]))->toThrow(ValidationException::class);
});

it('OAuth sign-up never produces a reserved name', function (): void {
    $mock = Mockery::mock(SocialiteUser::class);
    $mock->shouldReceive('getId')->andReturn('provider-user-id');
    $mock->shouldReceive('getEmail')->andReturn('oauth@example.com');
    $mock->shouldReceive('getName')->andReturn('Moderator');
    $mock->shouldReceive('getNickname')->andReturn(null);
    $mock->shouldReceive('getAvatar')->andReturn(null);
    $mock->token = 'access-token';
    $mock->refreshToken = 'refresh-token';
    $mock->user = ['mfa_enabled' => false, 'verified' => true];
    Socialite::shouldReceive('driver->user')->andReturn($mock);

    $this->get('/login/discord/callback');

    $user = User::query()->where('email', 'oauth@example.com')->sole();

    expect($user->name)->not->toBe('Moderator')
        ->and(User::isReservedName($user->name))->toBeFalse();
});
