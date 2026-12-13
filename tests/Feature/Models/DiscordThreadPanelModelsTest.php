<?php

declare(strict_types=1);

use App\Models\DiscordAuthor;
use App\Models\DiscordMessage;
use App\Models\Mod;
use App\Models\ModDiscordThread;

it('round-trips a snowflake above 2^53', function (): void {
    DiscordMessage::factory()->create(['id' => 1449152187339276299]);

    $id = DiscordMessage::query()->find(1449152187339276299)->id;

    expect($id)->toBe(1449152187339276299)
        ->and((string) $id)->toBe('1449152187339276299');
});

it('deletes thread requests with their mod', function (): void {
    $mod = Mod::factory()->create();
    $request = ModDiscordThread::factory()->create(['mod_id' => $mod->id]);

    $mod->delete();

    expect(ModDiscordThread::query()->whereKey($request->id)->exists())->toBeFalse();
});

it('returns only the approved request as approvedDiscordThread', function (): void {
    $mod = Mod::factory()->create();
    ModDiscordThread::factory()->create(['mod_id' => $mod->id]);
    ModDiscordThread::factory()->denied()->create(['mod_id' => $mod->id]);
    $approved = ModDiscordThread::factory()->approved()->create(['mod_id' => $mod->id]);

    expect($mod->approvedDiscordThread->id)->toBe($approved->id);
});

it('builds the author name style from the role colours', function (?int $color, ?int $secondary, ?int $tertiary, ?string $expected): void {
    $author = DiscordAuthor::factory()->make(['color' => $color, 'color_secondary' => $secondary, 'color_tertiary' => $tertiary]);

    expect($author->nameStyle())->toBe($expected);
})->with([
    'no colour' => [null, null, null, null],
    'one colour' => [0xA9C9FF, null, null, 'color: #a9c9ff'],
    'two colours' => [0xA60F3C, 0xFF7B50, null, 'background-image: linear-gradient(90deg, #a60f3c, #ff7b50); -webkit-background-clip: text; background-clip: text; color: transparent'],
    'three colours' => [0xA9C9FF, 0xFFBBEC, 0xFFC3A0, 'background-image: linear-gradient(90deg, #a9c9ff, #ffbbec, #ffc3a0); -webkit-background-clip: text; background-clip: text; color: transparent'],
]);
