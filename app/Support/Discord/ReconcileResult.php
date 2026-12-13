<?php

declare(strict_types=1);

namespace App\Support\Discord;

use App\Models\DiscordMessage;
use Illuminate\Support\Collection;

final readonly class ReconcileResult
{
    /**
     * @param  Collection<int, DiscordMessage>  $newer
     * @param  Collection<int, DiscordMessage>  $changed
     * @param  list<string>  $deletedIds
     */
    public function __construct(
        public bool $reset,
        public Collection $newer,
        public Collection $changed,
        public array $deletedIds,
    ) {}
}
