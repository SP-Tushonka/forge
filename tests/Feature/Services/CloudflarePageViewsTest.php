<?php

declare(strict_types=1);

use App\Enums\StatsSubject;
use App\Services\CloudflareAnalyticsService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Tests\Support\StatsFixtures;

beforeEach(function (): void {
    config([
        'services.cloudflare.analytics_token' => 'test-token',
        'services.cloudflare.zone_id' => 'zone-123',
        'services.cloudflare.api_host' => 'api.example.test',
        'app.url' => 'https://forge.example.test',
    ]);
    $this->service = resolve(CloudflareAnalyticsService::class);
    $this->since = CarbonImmutable::parse('2026-09-17 00:00:00', 'UTC');
    $this->until = CarbonImmutable::parse('2026-09-18 00:00:00', 'UTC');
});

it('returns null when Cloudflare analytics are not configured', function (): void {
    config(['services.cloudflare.analytics_token' => null]);

    expect($this->service->pageViews(StatsSubject::Mod, $this->since, $this->until))->toBeNull();
});

it('counts views per mod from mod page paths only', function (): void {
    Http::fake(['api.cloudflare.com/*' => Http::response(StatsFixtures::cloudflareGroups([
        StatsFixtures::pageViews('/mod/12/realism', 5),
        StatsFixtures::pageViews('/mod/12/old-slug/', 3),
        StatsFixtures::pageViews('/mod/34/weapons', 2),
        StatsFixtures::pageViews('/mod/download/12/realism/1.0.0', 9),
        StatsFixtures::pageViews('/mod/12/edit', 4),
        StatsFixtures::pageViews('/mod/12/realism/stats', 6),
        StatsFixtures::pageViews('/mod/create', 7),
    ]))]);

    expect($this->service->pageViews(StatsSubject::Mod, $this->since, $this->until)->counts)->toBe([12 => 8, 34 => 2]);
});

it('drops loads by Cloudflare-verified bots', function (): void {
    Http::fake(['api.cloudflare.com/*' => Http::response(StatsFixtures::cloudflareGroups([
        StatsFixtures::pageViews('/mod/12/realism', 5),
        StatsFixtures::pageViews('/mod/12/realism', 50, 'Search Engine Crawler'),
    ]))]);

    expect($this->service->pageViews(StatsSubject::Mod, $this->since, $this->until)->counts)->toBe([12 => 5]);
});

it('queries the site host, not the API host, over the given window', function (): void {
    Http::fake(['api.cloudflare.com/*' => Http::response(StatsFixtures::cloudflareGroups([]))]);

    $this->service->pageViews(StatsSubject::Mod, $this->since, $this->until);

    Http::assertSent(fn ($request): bool => data_get($request->data(), 'variables.host') === 'forge.example.test'
        && data_get($request->data(), 'variables.since') === '2026-09-17T00:00:00Z'
        && data_get($request->data(), 'variables.until') === '2026-09-18T00:00:00Z'
        && str_contains((string) data_get($request->data(), 'query'), 'clientRequestPath_like: "/mod/%"')
        && str_contains((string) data_get($request->data(), 'query'), 'avg { sampleInterval }'));
});

it('tells a sampled answer from a full one', function (array $groups, bool $sampled): void {
    Http::fake(['api.cloudflare.com/*' => Http::response(StatsFixtures::cloudflareGroups($groups))]);

    expect($this->service->pageViews(StatsSubject::Mod, $this->since, $this->until)->sampled)->toBe($sampled);
})->with([
    'every group sampled' => [[StatsFixtures::pageViews('/mod/1/a', 20, interval: 10), StatsFixtures::pageViews('/mod/2/b', 10, interval: 10)], true],
    'only the busiest paths sampled' => [[StatsFixtures::pageViews('/mod/1/a', 20, interval: 10), StatsFixtures::pageViews('/mod/2/b', 1)], false],
    'an empty answer' => [[], true],
]);

it('calls a split day sampled when one of its halves is', function (int $firstHalf, int $secondHalf): void {
    Http::fakeSequence('api.cloudflare.com/*')
        ->push(StatsFixtures::cloudflareGroups(array_fill(0, 10000, StatsFixtures::pageViews('/mod/1/a', 1))))
        ->push(StatsFixtures::cloudflareGroups([StatsFixtures::pageViews('/mod/1/a', 10, interval: $firstHalf)]))
        ->push(StatsFixtures::cloudflareGroups([StatsFixtures::pageViews('/mod/1/a', 10, interval: $secondHalf)]));

    $views = $this->service->pageViews(StatsSubject::Mod, $this->since, $this->until);

    expect($views->sampled)->toBeTrue()
        ->and($views->counts)->toBe([1 => 20]);
})->with([
    'first half' => [10, 1],
    'second half' => [1, 10],
]);

it('splits the window when a response reaches the row limit', function (): void {
    Http::fakeSequence('api.cloudflare.com/*')
        ->push(StatsFixtures::cloudflareGroups(array_fill(0, 10000, StatsFixtures::pageViews('/mod/1/a', 1))))
        ->push(StatsFixtures::cloudflareGroups([StatsFixtures::pageViews('/mod/1/a', 3)]))
        ->push(StatsFixtures::cloudflareGroups([StatsFixtures::pageViews('/mod/2/b', 4)]));

    $views = $this->service->pageViews(StatsSubject::Mod, $this->since, $this->until);

    expect($views->counts)->toBe([1 => 3, 2 => 4])
        ->and($views->sampled)->toBeFalse();
    Http::assertSentCount(3);
});

it('returns null when any request fails, even after a split', function (): void {
    Http::fakeSequence('api.cloudflare.com/*')
        ->push(StatsFixtures::cloudflareGroups(array_fill(0, 10000, StatsFixtures::pageViews('/mod/1/a', 1))))
        ->push(StatsFixtures::cloudflareGroups([StatsFixtures::pageViews('/mod/1/a', 3)]))
        ->pushStatus(500)
        ->pushStatus(500)
        ->pushStatus(500)
        ->pushStatus(500);

    expect($this->service->pageViews(StatsSubject::Mod, $this->since, $this->until))->toBeNull();
});

it('returns null when the GraphQL response carries errors', function (): void {
    Http::fake(['api.cloudflare.com/*' => Http::response(['errors' => [['message' => 'boom']]])]);

    expect($this->service->pageViews(StatsSubject::Mod, $this->since, $this->until))->toBeNull();
});

it('counts views per addon from addon page paths only', function (): void {
    Http::fake(['api.cloudflare.com/*' => Http::response(StatsFixtures::cloudflareGroups([
        StatsFixtures::pageViews('/addon/12/name', 5),
        StatsFixtures::pageViews('/addon/12/old/', 3),
        StatsFixtures::pageViews('/addon/12/name/stats', 6),
        StatsFixtures::pageViews('/addon/12/name/collaborators', 2),
        StatsFixtures::pageViews('/addon/12/edit', 4),
        StatsFixtures::pageViews('/addon/download/12/name/1.0.0', 9),
        StatsFixtures::pageViews('/mod/12/name', 7),
    ]))]);

    expect($this->service->pageViews(StatsSubject::Addon, $this->since, $this->until)->counts)->toBe([12 => 8]);
    Http::assertSent(fn ($request): bool => str_contains((string) data_get($request->data(), 'query'), 'clientRequestPath_like: "/addon/%"'));
});
