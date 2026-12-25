<?php

declare(strict_types=1);

use App\Enums\StatsSubject;
use App\Support\DataTransferObjects\SiteStatsFilters;
use App\Support\DataTransferObjects\StatsRange;

it('keys all lines apart from Legacy and both kinds apart from one', function (): void {
    $range = StatsRange::make(30, 'daily');
    $keys = [
        (new SiteStatsFilters(null, null, $range))->cacheKey(),
        (new SiteStatsFilters(null, 0, $range))->cacheKey(),
        (new SiteStatsFilters(StatsSubject::Mod, null, $range))->cacheKey(),
    ];

    expect(array_unique($keys))->toHaveCount(3)
        ->and((new SiteStatsFilters(null, null, $range))->kinds())->toBe([StatsSubject::Mod, StatsSubject::Addon])
        ->and((new SiteStatsFilters(StatsSubject::Addon, null, $range))->kinds())->toBe([StatsSubject::Addon]);
});

it('includes every line when none is picked, otherwise only the picked one', function (?int $picked, array $included): void {
    $filters = new SiteStatsFilters(null, $picked, StatsRange::make(30, 'daily'));

    expect(array_values(array_filter([0, 4001, 5000], $filters->includesLine(...))))->toBe($included);
})->with([
    'no line' => [null, [0, 4001, 5000]],
    'Legacy' => [0, [0]],
    'SPT 4.1' => [4001, [4001]],
]);
