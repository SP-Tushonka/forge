<?php

declare(strict_types=1);

use App\Models\User;
use App\Models\UserWarning;

it('maps active warning counts to automatic bans', function (int $count, ?string $duration): void {
    expect(UserWarning::banDurationFor($count))->toBe($duration);
})->with([[0, null], [1, null], [2, '7_days'], [3, '30_days'], [4, 'permanent'], [7, 'permanent']]);

it('expires two years after it is issued', function (): void {
    $this->freezeSecond();
    $warning = UserWarning::query()->create([
        'user_id' => User::factory()->create()->id,
        'issued_by_id' => User::factory()->moderator()->create()->id,
        'reason' => 'r', 'user_message' => 'm',
    ]);

    expect($warning->expires_at->equalTo(now()->addYears(2)))->toBeTrue();
});

it('stops counting a warning issued exactly two years ago', function (): void {
    $this->freezeSecond();
    $user = User::factory()->create();
    UserWarning::factory()->for($user)->create(['expires_at' => now()]);
    UserWarning::factory()->for($user)->create(['expires_at' => now()->addSecond()]);

    expect($user->warnings()->active()->count())->toBe(1)
        ->and($user->warnings()->expired()->count())->toBe(1);
});
