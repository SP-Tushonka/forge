<?php

declare(strict_types=1);

use App\Models\License;
use App\Models\Mod;
use App\Models\User;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->withoutDefer();

    $this->customLicense = License::query()->firstOrCreate(['name' => License::CUSTOM_NAME], ['link' => '']);
    $this->owner = User::factory()->create();
});

/**
 * An unpublished mod owned by the acting owner, carrying exactly one GitHub source link.
 *
 * @param  array<string, mixed>  $attributes
 */
function publishableMod(array $attributes = []): Mod
{
    $mod = Mod::factory()->create(['owner_id' => test()->owner->id, 'published_at' => null, 'disabled' => false, ...$attributes]);

    $mod->sourceCodeLinks()->delete();
    $mod->sourceCodeLinks()->create(['url' => 'https://github.com/owner/repo', 'label' => '']);

    return $mod->refresh();
}

function publishFromMenu(Mod $mod): Testable
{
    return Livewire::actingAs(test()->owner)
        ->test('mod.action', [
            'modId' => $mod->id,
            'modName' => $mod->name,
            'modFeatured' => false,
            'modDisabled' => false,
            'modPublished' => false,
        ])
        ->call('publish');
}

it('publishes a custom-licensed mod when its licence file is there', function (): void {
    // A closure per request: the service reads the streamed body, and a shared response would be spent after one.
    Http::fake(['raw.githubusercontent.com/*' => fn (): PromiseInterface => Http::response('MIT License', 200)]);

    $mod = publishableMod(['license_id' => $this->customLicense->id]);

    publishFromMenu($mod);

    expect($mod->fresh()->published_at)->not->toBeNull();
});

it('refuses to publish a custom-licensed mod when the licence file is missing', function (): void {
    Http::fake(['raw.githubusercontent.com/*' => Http::response('', 404)]);

    $mod = publishableMod(['license_id' => $this->customLicense->id]);

    publishFromMenu($mod)->assertDispatched(
        'toast-show',
        fn (string $event, array $params): bool => ($params['slots']['heading'] ?? null) === 'License not verified',
    );

    expect($mod->fresh()->published_at)->toBeNull();
});

it('refuses when the host cannot be reached', function (): void {
    Http::fake(['raw.githubusercontent.com/*' => Http::response('', 503)]);

    $mod = publishableMod(['license_id' => $this->customLicense->id]);

    publishFromMenu($mod);

    expect($mod->fresh()->published_at)->toBeNull();
});

it('publishes a normal-licensed mod without checking anything, flagged or not', function (bool $flagged): void {
    Http::fake();

    $mod = publishableMod([
        'license_id' => License::factory()->create(['name' => 'MIT'])->id,
        'license_unpublished_at' => $flagged ? now() : null,
    ]);

    publishFromMenu($mod);

    Http::assertNothingSent();
    expect($mod->fresh()->published_at)->not->toBeNull();
})->with(['never flagged' => false, 'flagged, then switched to MIT' => true]);

it('charges the shared per-user attempt', function (): void {
    Http::fake(['raw.githubusercontent.com/*' => fn (): PromiseInterface => Http::response('MIT License', 200)]);

    publishFromMenu(publishableMod(['license_id' => $this->customLicense->id]));

    expect(RateLimiter::attempts('custom-license:'.$this->owner->id))->toBe(1);
});

it('renders the menu without querying licenses or source links, which only publishing needs', function (): void {
    $mod = publishableMod(['license_id' => $this->customLicense->id]);

    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    Livewire::actingAs($this->owner)->test('mod.action', [
        'modId' => $mod->id,
        'modName' => $mod->name,
        'modFeatured' => false,
        'modDisabled' => false,
        'modPublished' => false,
    ]);

    expect(collect($queries)->filter(fn (string $sql): bool => str_contains($sql, 'source_code_links') || str_contains($sql, '"licenses"')))->toBeEmpty();
});

it('clears the license flag when it publishes', function (): void {
    Http::fake(['raw.githubusercontent.com/*' => fn (): PromiseInterface => Http::response('MIT License', 200)]);

    $mod = publishableMod(['license_id' => $this->customLicense->id, 'license_unpublished_at' => now()]);

    publishFromMenu($mod);

    expect($mod->fresh()->license_unpublished_at)->toBeNull();
});
