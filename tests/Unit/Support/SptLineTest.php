<?php

declare(strict_types=1);

use App\Support\Stats\SptLine;

it('round-trips lines through slugs', function (int $line, string $slug, string $label): void {
    expect(SptLine::slug($line))->toBe($slug)
        ->and(SptLine::parse($slug))->toBe($line)
        ->and(SptLine::label($line))->toBe($label);
})->with([
    [SptLine::encode(5, 0), '5.0', 'SPT 5.0'],
    [4001, '4.1', 'SPT 4.1'],
    [3011, '3.11', 'SPT 3.11'],
    [SptLine::LEGACY, 'legacy', 'Legacy'],
]);

it('encodes major and minor into one sortable number', function (): void {
    expect(SptLine::encode(4, 1))->toBe(4001)
        ->and(SptLine::encode(3, 11))->toBe(3011);
});

it('rejects slugs that are not a line', function (string $slug): void {
    expect(SptLine::parse($slug))->toBeNull();
})->with(['', '4', '4.1.3', 'abc', '4.1000', '-1.0', '04.1', '0.0', "4.1\n", 'Legacy']);
