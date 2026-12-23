<?php

declare(strict_types=1);

namespace App\Rules;

use App\Models\Ban;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

final class NotBannedEmail implements ValidationRule
{
    public const string MESSAGE = "This email address can't be used to create an account. Contact us if you think this is a mistake.";

    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=):PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && Ban::coversEmail($value)) {
            $fail(self::MESSAGE);
        }
    }
}
