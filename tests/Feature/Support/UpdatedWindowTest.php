<?php

declare(strict_types=1);

use App\Support\UpdatedWindow;

beforeEach(fn () => $this->travelTo('2026-12-21 15:00:00'));

it('counts a preset back from now', function (): void {
    $window = UpdatedWindow::resolve('7d', '2026-03-01', '2026-03-31', 'UTC');

    expect($window->preset)->toBe('7d')
        ->and($window->start()->toIso8601String())->toBe('2026-12-14T15:00:00+00:00')
        ->and($window->end())->toBeNull();
});

it('labels every preset', function (string $preset, string $start, string $chip, string $short): void {
    $window = UpdatedWindow::resolve($preset, '', '', 'UTC');

    expect($window->start()->toIso8601String())->toBe($start)
        ->and($window->label())->toBe($chip)
        ->and($window->shortLabel())->toBe($short);
})->with([
    ['24h', '2026-12-20T15:00:00+00:00', 'Updated: last 24 hours', '24 hours'],
    ['7d', '2026-12-14T15:00:00+00:00', 'Updated: last 7 days', '7 days'],
    ['14d', '2026-12-07T15:00:00+00:00', 'Updated: last 14 days', '14 days'],
    ['30d', '2026-11-21T15:00:00+00:00', 'Updated: last 30 days', '30 days'],
    ['1y', '2025-12-21T15:00:00+00:00', 'Updated: last year', '1 year'],
]);

it('turns custom dates into whole days in the viewer timezone', function (): void {
    $window = UpdatedWindow::resolve('', '2026-03-01', '2026-03-31', 'America/New_York');

    expect($window->preset)->toBeNull()
        ->and($window->start()->toIso8601String())->toBe('2026-03-01T05:00:00+00:00')
        ->and($window->end()->toIso8601String())->toBe('2026-04-01T04:00:00+00:00')
        ->and($window->label())->toBe('Updated: 1 Mar 2026 to 31 Mar 2026')
        ->and($window->shortLabel())->toBe('Custom range');
});

it('ends a To day at the next local midnight across a clock change', function (): void {
    expect(UpdatedWindow::resolve('', '', '2026-03-29', 'Europe/Madrid')->end()->toIso8601String())
        ->toBe('2026-03-29T22:00:00+00:00');
});

it('swaps From and To when From is later', function (): void {
    $window = UpdatedWindow::resolve('', '2026-03-31', '2026-03-01', 'UTC');

    expect($window->start()->toDateString())->toBe('2026-03-01')
        ->and($window->label())->toBe('Updated: 1 Mar 2026 to 31 Mar 2026');
});

it('keeps an open end on either side', function (): void {
    $since = UpdatedWindow::resolve('', '2026-03-01', '', 'UTC');
    $until = UpdatedWindow::resolve('', '', '2026-03-31', 'UTC');

    expect($since->end())->toBeNull()
        ->and($since->label())->toBe('Updated: since 1 Mar 2026')
        ->and($until->start())->toBeNull()
        ->and($until->label())->toBe('Updated: until 31 Mar 2026');
});

it('labels a single day', function (): void {
    expect(UpdatedWindow::resolve('', '2026-03-01', '2026-03-01', 'UTC')->label())->toBe('Updated: 1 Mar 2026');
});

it('reads all time and unreadable input as no window', function (mixed $preset, mixed $from, mixed $to): void {
    expect(UpdatedWindow::resolve($preset, $from, $to, 'UTC'))->toBeNull();
})->with([
    'all time' => ['', '', ''],
    'unknown preset' => ['forever', '', ''],
    'impossible day' => ['', '2026-02-31', ''],
    'impossible month and a word' => ['', '2026-13-01', 'yesterday'],
    'other date format' => ['', '01/03/2026', ''],
    'arrays and null' => [['7d'], ['2026-03-01'], null],
    'trailing newline' => ['', "2026-03-01\n", ''],
    'a To day with no next day' => ['', '', '9999-12-31'],
]);
