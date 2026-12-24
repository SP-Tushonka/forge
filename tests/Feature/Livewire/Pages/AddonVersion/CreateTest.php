<?php

declare(strict_types=1);

use App\Models\Addon;
use App\Models\Mod;
use App\Models\Scopes\PublishedScope;
use App\Models\User;
use App\Models\VerificationResult;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;

it('says a held version goes public once it passes', function (): void {
    Queue::fake();
    config()->set('honeypot.enabled', false);
    config()->set('verification.auto_enabled', true);
    Http::fake([
        '*' => Http::response('', 200, [
            'content-type' => 'application/octet-stream',
            'content-disposition' => 'attachment; filename="addon.7z"',
            'content-length' => '1048576',
        ]),
    ]);

    $user = User::factory()->withMfa()->create();
    $addon = Addon::factory()->create(['mod_id' => Mod::factory()->create()->id, 'owner_id' => $user->id]);

    Livewire::actingAs($user)
        ->test('pages::addon-version.create', ['addon' => $addon])
        ->set('version', '1.0.0')
        ->set('description', 'First release')
        ->set('link', 'https://example.com/addon.7z')
        ->set('modVersionConstraint', '^1.0.0')
        ->set('virusTotalLinks', [['url' => 'https://www.virustotal.com/gui/file/'.str_repeat('a', 64), 'label' => '']])
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? '') === 'It goes public once it passes the file check.');
});

it('holds and checks a version whose link is over 255 characters', function (): void {
    Queue::fake();
    config()->set('honeypot.enabled', false);
    config()->set('verification.auto_enabled', true);
    Http::fake([
        '*' => Http::response('', 200, [
            'content-type' => 'application/octet-stream',
            'content-length' => '1048576',
        ]),
    ]);

    $user = User::factory()->withMfa()->create();
    $addon = Addon::factory()->create(['mod_id' => Mod::factory()->create()->id, 'owner_id' => $user->id]);
    $link = Str::padRight('https://example.com/', 297, 'a').'.7z';

    Livewire::actingAs($user)
        ->test('pages::addon-version.create', ['addon' => $addon])
        ->set('version', '1.0.0')
        ->set('description', 'First release')
        ->set('link', $link)
        ->set('modVersionConstraint', '^1.0.0')
        ->set('virusTotalLinks', [['url' => 'https://www.virustotal.com/gui/file/'.str_repeat('a', 64), 'label' => '']])
        ->call('save')
        ->assertHasNoErrors();

    $addonVersion = $addon->versions()->withoutGlobalScope(PublishedScope::class)->sole();

    expect($addonVersion->isHeld())->toBeTrue()
        ->and(VerificationResult::query()->sole()->download_url)->toBe($link);
});

it('refuses a link over 500 characters without requesting it', function (): void {
    config()->set('honeypot.enabled', false);
    Http::fake();

    $user = User::factory()->withMfa()->create();
    $addon = Addon::factory()->create(['mod_id' => Mod::factory()->create()->id, 'owner_id' => $user->id]);

    Livewire::actingAs($user)
        ->test('pages::addon-version.create', ['addon' => $addon])
        ->set('link', Str::padRight('https://example.com/', 498, 'a').'.7z')
        ->call('save')
        ->assertHasErrors(['link' => 'max']);

    Http::assertNothingSent();
});

it('refuses a link to a scan that is still running', function (): void {
    config()->set('honeypot.enabled', false);
    config()->set('verification.auto_enabled', true);

    $user = User::factory()->withMfa()->create();
    $addon = Addon::factory()->create(['mod_id' => Mod::factory()->create()->id, 'owner_id' => $user->id]);

    Livewire::actingAs($user)
        ->test('pages::addon-version.create', ['addon' => $addon])
        ->set('virusTotalLinks.0.url', 'https://www.virustotal.com/gui/file-analysis/abc123')
        ->call('save')
        ->assertHasErrors('virusTotalLinks.0.url');
});
