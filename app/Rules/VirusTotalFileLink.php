<?php

declare(strict_types=1);

namespace App\Rules;

use App\Models\VirusTotalLink;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * A VirusTotal link has to name the file it is a scan of, so the file check can compare the two. Links already saved are
 * accepted as they are, so an old one doesn't block other edits.
 */
final readonly class VirusTotalFileLink implements ValidationRule
{
    /**
     * @param  list<string>  $savedUrls
     */
    public function __construct(private array $savedUrls = []) {}

    /**
     * @param  Closure(string, ?string=):PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (in_array($value, $this->savedUrls, true)) {
            return;
        }

        if (! is_string($value) || VirusTotalLink::sha256FromUrl($value) === null) {
            $fail(__('Link to the finished scan of your file. The address looks like https://www.virustotal.com/gui/file/ followed by 64 characters.'));
        }
    }
}
