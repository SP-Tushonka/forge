<?php

declare(strict_types=1);

use App\Http\Middleware\IssueFilesPass;
use Illuminate\Support\Facades\Date;
use Livewire\Livewire;

beforeEach(function (): void {
    config()->set('services.cloudflare.files_pass_secret', 'mysecrettoken');
});

it('gives a guest a pass that Cloudflare can check', function (): void {
    $this->travelTo(Date::createFromTimestamp(1484063787));

    // The MAC was computed with openssl, and Cloudflare accepted passes built the same way.
    $this->get('/')->assertOk()->assertPlainCookie(
        IssueFilesPass::COOKIE,
        'files1484063787-x8uEQfMbxvvX7NYv74AGUVZN_8yDwtYKfMusV6cFhrs',
    );
});

it('shares the pass with the files host for a day', function (): void {
    config()->set('app.url', 'https://sp-mod.com');
    $this->freezeSecond();

    $cookie = $this->get('/')->getCookie(IssueFilesPass::COOKIE, decrypt: false);

    expect($cookie->getDomain())->toBe('sp-mod.com')
        ->and($cookie->getExpiresTime())->toBe(now()->addDay()->getTimestamp())
        ->and($cookie->isSecure())->toBeTrue()
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getSameSite())->toBe('lax');
});

it('takes the lifetime from the config, on the cookie and on the privacy page', function (): void {
    config()->set('services.cloudflare.files_pass_lifetime', 60);
    $this->freezeSecond();

    $response = $this->get('/privacy-policy')->assertOk()->assertSeeText('and lasts 1 hour');

    expect($response->getCookie(IssueFilesPass::COOKIE, decrypt: false)->getExpiresTime())
        ->toBe(now()->addHour()->getTimestamp());
});

it('renews the pass on Livewire requests', function (): void {
    $this->post(Livewire::getUpdateUri(), ['components' => []], ['X-Livewire' => 'true'])
        ->assertPlainCookie(IssueFilesPass::COOKIE);
});

it('never gives a pass to API clients', function (): void {
    $this->getJson('/api/v0/ping')->assertOk()->assertCookieMissing(IssueFilesPass::COOKIE);
});

it('gives no pass without a secret', function (?string $secret): void {
    config()->set('services.cloudflare.files_pass_secret', $secret);

    $this->get('/')->assertOk()->assertCookieMissing(IssueFilesPass::COOKIE);
})->with([null, '']);
