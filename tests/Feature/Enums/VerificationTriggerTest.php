<?php

declare(strict_types=1);

use App\Enums\VerificationTrigger;

describe('label', function (): void {
    it('returns a human-readable label for every trigger', function (VerificationTrigger $trigger, string $expected): void {
        expect($trigger->label())->toBe($expected);
    })->with([
        'change detected' => [VerificationTrigger::ChangeDetected, 'Change Detected'],
        'manual' => [VerificationTrigger::Manual, 'Manual'],
        'upload' => [VerificationTrigger::Upload, 'Upload'],
        'link updated' => [VerificationTrigger::LinkUpdated, 'Link Updated'],
        'checks updated' => [VerificationTrigger::ChecksUpdated, 'Checks Updated'],
        'retry' => [VerificationTrigger::Retry, 'Automatic Retry'],
        'details updated' => [VerificationTrigger::DetailsUpdated, 'Details Updated'],
    ]);

    it('offers a non-empty label for every case', function (VerificationTrigger $trigger): void {
        expect($trigger->label())->toBeString()->not->toBeEmpty();
    })->with(VerificationTrigger::cases());
});

it('counts only checks the Forge starts on its own as background checks', function (): void {
    $background = array_filter(VerificationTrigger::cases(), fn (VerificationTrigger $trigger): bool => $trigger->isBackground());

    expect(array_values($background))->toBe([VerificationTrigger::ChecksUpdated, VerificationTrigger::Retry]);
});
