<?php

declare(strict_types=1);

use App\Enums\TrackingEventType;

it('posts every moderation action except comments and alt investigations', function (): void {
    $expected = array_filter(
        TrackingEventType::moderationActions(),
        fn (TrackingEventType $type): bool => $type !== TrackingEventType::ALT_INVESTIGATION && ! str_starts_with($type->value, 'comment_'),
    );
    $actual = array_filter(TrackingEventType::cases(), fn (TrackingEventType $type): bool => $type->postsToStaffDiscord());

    expect(array_values($actual))->toEqualCanonicalizing(array_values($expected))
        ->and($actual)->toHaveCount(46);
});
