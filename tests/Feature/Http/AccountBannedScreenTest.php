<?php

declare(strict_types=1);

use App\Http\Middleware\RejectBannedUser;
use App\Models\User;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Mechanisms\PersistentMiddleware\PersistentMiddleware;

it('explains a warning ban with the latest warning message', function (): void {
    $this->freezeSecond();
    $user = User::factory()->create();
    $user->ban(['comment' => 'Stop posting links.', 'metas' => ['active_warnings' => 3], 'expired_at' => now()->addMonth()]);

    $response = $this->actingAs($user)->get(route('home'));

    expect(Str::squish((string) $response->getContent()))
        ->toContain('You reached 3 active warnings, which means a 30-day ban.');

    $response->assertStatus(403)
        ->assertSee('Your account is banned')
        ->assertSee('Stop posting links.')
        ->assertSee('Warnings expire 2 years after they were issued.')
        ->assertSee('To appeal, email');
});

it('drops the automatic length after a warning ban is changed', function (): void {
    $this->freezeSecond();
    $user = User::factory()->create();
    $user->ban(['comment' => 'Reduced after appeal', 'metas' => ['active_warnings' => 3, 'changed' => true], 'expired_at' => now()->addDays(3)]);

    $this->actingAs($user)->get(route('home'))
        ->assertStatus(403)
        ->assertSee('Reason:')
        ->assertSee('Reduced after appeal')
        ->assertSee(now()->addDays(3)->format('F j, Y'))
        ->assertDontSee('active warnings')
        ->assertDontSee('Latest warning');
});

it('shows a manual ban reason', function (): void {
    $this->freezeSecond();
    $user = User::factory()->create();
    $user->ban(['comment' => 'Harassment', 'expired_at' => now()->addDays(3)]);

    $this->actingAs($user)->get(route('home'))
        ->assertStatus(403)
        ->assertSee('Harassment')
        ->assertDontSee('active warnings');
});

it('shows the permanent ban when bans overlap', function (): void {
    $this->freezeSecond();
    $user = User::factory()->create();
    $user->ban(['comment' => 'Temporary', 'expired_at' => now()->addDays(5)]);
    $user->ban(['comment' => 'Forever']);

    $this->actingAs($user)->get(route('home'))
        ->assertStatus(403)
        ->assertSee('This ban is permanent.');
});

it('escapes the message', function (): void {
    $user = User::factory()->create();
    $user->ban(['comment' => '<script>alert(1)</script>']);

    $this->actingAs($user)->get(route('home'))->assertStatus(403)->assertDontSeeHtml('<script>alert(1)</script>');
});

it('offers logging out, also when the screen opens in a popup over the page', function (): void {
    $user = User::factory()->create();
    $user->ban();

    $response = $this->actingAs($user)->get(route('home'))
        ->assertStatus(403)
        ->assertSeeInOrder(['To keep using the site without your account, log out.', 'Log Out']);

    // Without target="_top" only the popup would log out, not the page behind it.
    expect(Str::squish((string) $response->getContent()))
        ->toContain(sprintf('<form method="POST" action="%s" target="_top"', route('logout')));
});

it('lets a banned member log out and browse as a guest', function (): void {
    $user = User::factory()->create();
    $user->ban();

    $this->actingAs($user)->post(route('logout'))->assertRedirect('/');

    $this->assertGuest();
    $this->get(route('home'))->assertOk();
    $this->get(route('mods'))->assertOk();
});

it('still blocks everything else for a banned member', function (string $method, string $route): void {
    $user = User::factory()->create();
    $user->ban();

    $this->actingAs($user)->call($method, route($route))->assertStatus(403)->assertSee('Your account is banned');

    $this->assertAuthenticatedAs($user);
})->with([
    ['GET', 'mods'],
    ['GET', 'profile.show'],
    ['PUT', 'user-password.update'],
]);

it('lets members who are not banned through', function (): void {
    $this->actingAs(User::factory()->create())->get(route('home'))->assertOk();
});

it('registers the ban check on web routes and Livewire requests', function (): void {
    expect(resolve(PersistentMiddleware::class)->getPersistentMiddleware())->toContain(RejectBannedUser::class)
        ->and(resolve(Router::class)->gatherRouteMiddleware(Route::getRoutes()->getByName('home')))->toContain(RejectBannedUser::class);
});
