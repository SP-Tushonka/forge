<?php

declare(strict_types=1);

use App\Rules\SingleMinorVersionRange;

/**
 * Run the SingleMinorVersionRange rule and return the failure message, or null when validation passed.
 */
function runSingleMinorVersionRangeRule(string $value): ?string
{
    $message = null;
    (new SingleMinorVersionRange)->validate('constraint', $value, function (string $msg) use (&$message): void {
        $message = $msg;
    });

    return $message;
}

describe('SingleMinorVersionRange rule', function (): void {
    it('passes ranges inside one minor version', function (string $constraint): void {
        expect(runSingleMinorVersionRangeRule($constraint))->toBeNull();
    })->with(['~4.1.0', '~4.1.3', '4.1.6', '>4.1.3 <4.2.0', '~5.0.0']);

    it('suggests the tilde form of the lowest version', function (): void {
        expect(runSingleMinorVersionRangeRule('>=4.1.3'))
            ->toBe('A range can only cover one SPT minor version. Use ~4.1.3 to cover 4.1.3 and later 4.1 patches.')
            ->and(runSingleMinorVersionRangeRule('~4.1'))
            ->toBe('A range can only cover one SPT minor version. Use ~4.1.0 to cover 4.1.0 and later 4.1 patches.');
    });

    it('asks for a lowest version when there is none', function (string $constraint): void {
        expect(runSingleMinorVersionRangeRule($constraint))
            ->toBe('A range can only cover one SPT minor version and must start from a version, for example ~4.1.3.');
    })->with(['*', '<4.1.5']);

    it('stays silent on unparsable input', function (): void {
        expect(runSingleMinorVersionRangeRule('not-a-constraint'))->toBeNull();
    });
});
