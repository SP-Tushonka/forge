<?php

declare(strict_types=1);

use App\Enums\ModSortOrder;

it('labels each sort order', function (ModSortOrder $order, string $label): void {
    expect($order->label())->toBe($label);
})->with([
    'created' => [ModSortOrder::Created, 'Newest'],
    'updated' => [ModSortOrder::Updated, 'Recently Updated'],
    'downloaded' => [ModSortOrder::Downloaded, 'Most Downloaded'],
    'favourited' => [ModSortOrder::Favourited, 'Most Favourited'],
    'endorsed' => [ModSortOrder::Endorsed, 'Most Endorsed'],
]);

it('rejects an unknown sort value', function (): void {
    expect(ModSortOrder::tryFrom('bogus'))->toBeNull();
});
