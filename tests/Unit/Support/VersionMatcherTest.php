<?php

declare(strict_types=1);

use App\Support\VersionMatcher;

describe('VersionMatcher::satisfies', function (): void {
    it('matches versions that satisfy the constraint', function (): void {
        expect(VersionMatcher::satisfies('4.4.3', '~4.4.3'))->toBeTrue()
            ->and(VersionMatcher::satisfies('4.4.4', '~4.4.3'))->toBeTrue()
            ->and(VersionMatcher::satisfies('2.0.0', '^2.0.0'))->toBeTrue();
    });

    it('rejects versions that do not satisfy the constraint', function (): void {
        expect(VersionMatcher::satisfies('4.5.0', '~4.4.3'))->toBeFalse()
            ->and(VersionMatcher::satisfies('1.1.0', '~1.0.0'))->toBeFalse();
    });

    it('treats an unparsable version as a non-match instead of throwing', function (): void {
        // "4.4.1-FikaEnhanced" is valid SemVer but not a Composer-recognized stability label, so Composer throws on
        // it. The facade must absorb that so one malformed stored version cannot crash the comparison.
        expect(VersionMatcher::satisfies('4.4.1-FikaEnhanced', '~4.4.3'))->toBeFalse()
            ->and(VersionMatcher::satisfies('not-a-version', '*'))->toBeFalse();
    });

    it('treats an unparsable constraint as a non-match instead of throwing', function (): void {
        expect(VersionMatcher::satisfies('1.0.0', 'not-a-constraint'))->toBeFalse();
    });
});

describe('VersionMatcher::satisfiedBy', function (): void {
    it('returns only the matching versions', function (): void {
        expect(VersionMatcher::satisfiedBy(['4.4.2', '4.4.3', '4.5.0'], '~4.4.3'))->toBe(['4.4.3']);
    });

    it('skips unparsable versions but keeps the parsable matches', function (): void {
        // The malformed sibling must not poison the batch: the genuine match still comes through.
        expect(VersionMatcher::satisfiedBy(['4.4.1-FikaEnhanced', '4.4.3'], '~4.4.3'))->toBe(['4.4.3']);
    });

    it('returns an empty list when nothing matches', function (): void {
        expect(VersionMatcher::satisfiedBy(['1.0.0', '2.0.0'], '~4.4.3'))->toBeEmpty();
    });
});

describe('VersionMatcher::intersects', function (): void {
    it('detects overlapping constraints', function (): void {
        expect(VersionMatcher::intersects('~4.0.0', '>=4.0.0'))->toBeTrue()
            ->and(VersionMatcher::intersects('^4.1', '>=4.0.0'))->toBeTrue()
            ->and(VersionMatcher::intersects('>=3.0.0', '>=4.0.0'))->toBeTrue()
            ->and(VersionMatcher::intersects('~3.9.0 || ^4.0', '>=4.0.0'))->toBeTrue();
    });

    it('rejects disjoint constraints', function (): void {
        expect(VersionMatcher::intersects('~3.9.0', '>=4.0.0'))->toBeFalse()
            ->and(VersionMatcher::intersects('^2.0.0', '>=4.0.0'))->toBeFalse()
            ->and(VersionMatcher::intersects('<4.0.0', '>=4.0.0'))->toBeFalse();
    });

    it('treats unparsable constraints as a non-match instead of throwing', function (): void {
        expect(VersionMatcher::intersects('', '>=4.0.0'))->toBeFalse()
            ->and(VersionMatcher::intersects('not-a-constraint', '>=4.0.0'))->toBeFalse();
    });
});

describe('VersionMatcher sorting', function (): void {
    it('sorts ascending and descending', function (): void {
        expect(VersionMatcher::sort(['2.0.0', '1.0.0', '1.5.0']))->toBe(['1.0.0', '1.5.0', '2.0.0'])
            ->and(VersionMatcher::rsort(['2.0.0', '1.0.0', '1.5.0']))->toBe(['2.0.0', '1.5.0', '1.0.0']);
    });

    it('drops unparsable versions instead of throwing', function (): void {
        expect(VersionMatcher::sort(['2.0.0', '4.4.1-FikaEnhanced', '1.0.0']))->toBe(['1.0.0', '2.0.0']);
    });
});

describe('VersionMatcher validity checks', function (): void {
    it('recognizes Composer-parsable versions', function (): void {
        expect(VersionMatcher::isValidVersion('4.4.3'))->toBeTrue()
            ->and(VersionMatcher::isValidVersion('1.2.3+fika-enhanced'))->toBeTrue()
            ->and(VersionMatcher::isValidVersion('4.4.1-FikaEnhanced'))->toBeFalse()
            ->and(VersionMatcher::isValidVersion('not-a-version'))->toBeFalse();
    });

    it('recognizes valid and invalid constraints', function (): void {
        expect(VersionMatcher::isValidConstraint('~4.4.3'))->toBeTrue()
            ->and(VersionMatcher::isValidConstraint('^2.0 || >=3.1'))->toBeTrue()
            ->and(VersionMatcher::isValidConstraint('not-a-constraint'))->toBeFalse();
    });
});

describe('VersionMatcher::explainInvalidity', function (): void {
    it('steers well-formed SemVer with a bad label toward build metadata', function (): void {
        $reason = VersionMatcher::explainInvalidity('4.4.1-FikaEnhanced');

        expect($reason)->toContain('build metadata')
            ->and($reason)->toContain('4.4.1+fika-enhanced');
    });

    it('reports non-SemVer values as not a valid version number', function (): void {
        expect(VersionMatcher::explainInvalidity('not-a-version'))->toContain('not a valid semantic version number');
    });
});

describe('VersionMatcher::isNewer', function (): void {
    it('is true only for a strictly greater version', function (): void {
        expect(VersionMatcher::isNewer('1.5.0', '1.4.0'))->toBeTrue()
            ->and(VersionMatcher::isNewer('1.10.0', '1.9.0'))->toBeTrue()
            ->and(VersionMatcher::isNewer('2.0.0', '2.0.0-beta'))->toBeTrue()
            ->and(VersionMatcher::isNewer('1.4.0', '1.5.0'))->toBeFalse()
            ->and(VersionMatcher::isNewer('1.5.0', '1.5.0'))->toBeFalse();
    });

    it('ignores build metadata', function (): void {
        expect(VersionMatcher::isNewer('1.1.0+2', '1.1.0+1'))->toBeFalse();
    });

    it('falls back to major.minor.patch for labels Composer rejects', function (): void {
        expect(VersionMatcher::isNewer('2.0.0', '1.0.0-FikaEnhanced'))->toBeTrue()
            ->and(VersionMatcher::isNewer('1.0.0-FikaEnhanced', '1.0.0'))->toBeFalse();
    });

    it('treats an unparsable version as not newer instead of throwing', function (): void {
        expect(VersionMatcher::isNewer('not-a-version', '1.0.0'))->toBeFalse()
            ->and(VersionMatcher::isNewer('1.0.0', 'not-a-version'))->toBeFalse();
    });
});

describe('VersionMatcher::lowerBound', function (): void {
    it('returns the lowest version a constraint can match', function (string $constraint, string $expected): void {
        expect(VersionMatcher::lowerBound($constraint))->toBe($expected);
    })->with([
        ['>=4.1.3', '4.1.3'],
        ['>= 4.1.3', '4.1.3'],
        ['>4.1.3', '4.1.3'],
        ['~4.1', '4.1.0'],
        ['^4.0.0', '4.0.0'],
        ['4.1.6', '4.1.6'],
        ['~4.0.0 || ~4.1.0', '4.0.0'],
        ["\t4.1.6", '4.1.6'],
    ]);

    it('returns null without a lower bound or for unparsable input', function (string $constraint): void {
        expect(VersionMatcher::lowerBound($constraint))->toBeNull();
    })->with(['*', '<4.1.5', 'not-a-constraint', '']);
});

describe('VersionMatcher::withinOneMinorVersion', function (): void {
    it('accepts constraints that stay inside one minor line', function (string $constraint): void {
        expect(VersionMatcher::withinOneMinorVersion($constraint))->toBeTrue();
    })->with(['~4.1.0', '~4.1.3', '4.1.6', '>=4.1.3 <4.1.5', '>4.1.3 <4.2.0', '4.1.x', '4.1.*', '~5.0.0', '4.1.3 || 4.1.5']);

    it('rejects constraints that can reach another minor or major line', function (string $constraint): void {
        expect(VersionMatcher::withinOneMinorVersion($constraint))->toBeFalse();
    })->with(['~4.1', '>=4.1.3', '^4.1.0', '4.x', '~4', '*', '<4.1.5', '>4.0 <4.2', '>=4.0.13 <4.2.0', '~4.0.0 || ~4.1.0', 'not-a-constraint']);
});
