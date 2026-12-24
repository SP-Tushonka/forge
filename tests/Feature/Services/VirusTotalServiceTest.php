<?php

declare(strict_types=1);

use App\Exceptions\VerificationInterruptedException;
use App\Services\VirusTotalService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

beforeEach(function (): void {
    config()->set('services.virustotal.api_key', 'test-key');

    $this->service = resolve(VirusTotalService::class);
});

it('tells whether a scan exists', function (int $status, bool $exists): void {
    Http::fake(['*' => Http::response('', $status)]);

    expect($this->service->hasScan(str_repeat('a', 64)))->toBe($exists);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->url() === 'https://www.virustotal.com/api/v3/files/'.str_repeat('a', 64)
        && $request->hasHeader('x-apikey', 'test-key'));
})->with([
    'found' => [200, true],
    'missing' => [404, false],
]);

it('interrupts the check when VirusTotal cannot answer', function (Closure $answer): void {
    Http::fake(['*' => $answer]);

    expect(fn () => $this->service->hasScan(str_repeat('a', 64)))->toThrow(VerificationInterruptedException::class);
})->with([
    'wrong key' => [fn () => Http::response('', 401)],
    'daily requests used up' => [fn () => Http::response('', 429)],
    'down' => [fn () => Http::response('', 503)],
    'unreachable' => [fn (): never => throw new ConnectionException('Timed out')],
]);

it('waits when four requests went out in the last minute', function (): void {
    Sleep::fake(syncWithCarbon: true);
    Http::fake(['*' => Http::response('', 200)]);

    foreach (['a', 'b', 'c', 'd'] as $character) {
        $this->service->hasScan(str_repeat($character, 64));
    }

    Sleep::assertNeverSlept();

    $this->service->hasScan(str_repeat('e', 64));

    Sleep::assertSequence([Sleep::for(60)->seconds()]);
    Http::assertSentCount(5);
});

it('asks again only about scans it has not found yet', function (): void {
    Http::fake([
        '*/'.str_repeat('a', 64) => Http::response('', 200),
        '*/'.str_repeat('b', 64) => Http::response('', 404),
    ]);

    foreach (['a', 'a', 'b', 'b'] as $character) {
        $this->service->hasScan(str_repeat($character, 64));
    }

    Http::assertSentCount(3);
});
