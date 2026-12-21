<?php

declare(strict_types=1);

use App\Jobs\ArtisanCallJob;
use App\Jobs\SearchSyncJob;
use App\Models\Addon;
use App\Models\Mod;
use App\Models\ModList;
use App\Models\User;
use Illuminate\Support\Facades\Bus;

it('empties every search index before reimporting it', function (): void {
    Bus::fake();

    (new SearchSyncJob)->handle();

    $first = Bus::dispatched(ArtisanCallJob::class)->sole();
    $steps = collect($first->chained)->map(fn (string $job): mixed => unserialize($job))->prepend($first);
    $imports = $steps->whereInstanceOf(ArtisanCallJob::class)->where('command', 'scout:import');

    expect($imports->pluck('arguments')->values()->all())->toBe([
        ['model' => Addon::class, '--fresh' => true],
        ['model' => Mod::class, '--fresh' => true],
        ['model' => ModList::class, '--fresh' => true],
        ['model' => User::class, '--fresh' => true],
    ]);
});
