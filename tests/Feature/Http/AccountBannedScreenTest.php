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

    $this->actingAs($user)->get(route('home'))
        ->assertStatus(403)
        ->assertDontSee('<script>alert(1)</script>', false);
});

it('lets members who are not banned through', function (): void {
    $this->actingAs(User::factory()->create())->get(route('home'))->assertOk();
});

it('registers the ban check on web routes and Livewire requests', function (): void {
    expect(resolve(PersistentMiddleware::class)->getPersistentMiddleware())->toContain(RejectBannedUser::class)
        ->and(resolve(Router::class)->gatherRouteMiddleware(Route::getRoutes()->getByName('home')))->toContain(RejectBannedUser::class);
});
