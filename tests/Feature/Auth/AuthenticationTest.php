<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Auth;

describe('login page', function (): void {
    it('can be rendered', function (): void {
        $response = $this->get('/login');

        $response->assertStatus(200);
    });

    it('labels the divider above the Discord button', function (string $url): void {
        config(['services.discord.client_id' => 'id', 'services.discord.client_secret' => 'secret']);

        $this->get($url)->assertOk()->assertSee('Or continue with');
    })->with(['login' => '/login', 'register' => '/register']);
});

describe('authentication', function (): void {
    it('authenticates users with valid credentials', function (): void {
        $user = User::factory()->create();

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    });

    it('does not authenticate users with invalid password', function (): void {
        $user = User::factory()->create();

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $this->assertGuest();
        $response->assertSessionHasErrors(['email' => __('auth.failed')]);
    });

    it('does not authenticate users with null password', function (): void {
        $user = User::factory()->create();

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => null,
        ]);

        $this->assertGuest();
        $response->assertSessionHasErrors('password');
    });

    it('signs a member without a password back in through the remember-me cookie', function (): void {
        $user = User::factory()->create(['password' => null, 'remember_token' => 'remember-token-value']);
        $guard = Auth::guard('web');

        $this->withCookie($guard->getRecallerName(), $user->id.'|remember-token-value|'.$guard->hashPasswordForCookie(null))
            ->get(route('dashboard'))
            ->assertOk();

        $this->assertAuthenticatedAs($user);
    });

    it('does not authenticate a member without a password through the login form', function (string $password): void {
        $user = User::factory()->create(['password' => null]);

        $this->post('/login', ['email' => $user->email, 'password' => $password])->assertSessionHasErrors();

        $this->assertGuest();
    })->with(['empty' => '', 'blank' => ' ', 'any password' => 'password']);
});

describe('social authentication', function (): void {
    it('redirects to Discord for authentication', function (): void {
        $response = $this->get(route('login.socialite', ['provider' => 'discord']));

        $response->assertStatus(302);
        $response->assertRedirect();
    });
});
