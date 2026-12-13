<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\VersionMatcher;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * An SPT range may only cover the patch releases of one minor line, since a minor release very likely breaks mods.
 */
final class SingleMinorVersionRange implements ValidationRule
{
    /**
     * @param  Closure(string, ?string=):PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        /** @var string $value */
        if (! VersionMatcher::isValidConstraint($value) || VersionMatcher::withinOneMinorVersion($value)) {
            return;
        }

        $lower = VersionMatcher::lowerBound($value);

        if ($lower === null) {
            $fail(__('A range can only cover one SPT minor version and must start from a version, for example ~4.1.3.'));

            return;
        }

        $fail(__('A range can only cover one SPT minor version. Use ~:lower to cover :lower and later :line patches.', [
            'lower' => $lower,
            'line' => Str::beforeLast($lower, '.'),
        ]));
    }
}
