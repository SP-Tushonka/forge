<?php

declare(strict_types=1);

namespace App\Support\DataTransferObjects;

/**
 * Page views per mod or addon ID. When sampled, Cloudflare read about one request in ten: the total is close, but the
 * counts per item are rounded and items with few views are missing.
 */
final readonly class PageViews
{
    /**
     * @param  array<int, int>  $counts
     */
    public function __construct(
        public array $counts,
        public bool $sampled,
    ) {}

    public function plus(self $other): self
    {
        $counts = $this->counts;

        foreach ($other->counts as $id => $count) {
            $counts[$id] = ($counts[$id] ?? 0) + $count;
        }

        return new self($counts, $this->sampled || $other->sampled);
    }
}
