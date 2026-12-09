<?php

declare(strict_types=1);

namespace App\Rules;

use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\SptVersion;
use App\Support\VersionMatcher;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Translation\PotentiallyTranslatedString;

final readonly class NoBuildOverlap implements ValidationRule
{
    public function __construct(private ModVersion $modVersion, private ?int $ignoreBuildId = null) {}

    /**
     * Fail when the range intersects another build's range, disabled builds included.
     *
     * @param  Closure(string, ?string=):PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        $others = $this->modVersion->builds()
            ->when($this->ignoreBuildId !== null, fn (Builder $query): Builder => $query->whereKeyNot($this->ignoreBuildId))
            ->with(['sptVersions', 'visibleSptVersions', 'latestSptVersion'])
            ->get();

        foreach ($others as $other) {
            if (! VersionMatcher::intersects($value, $other->spt_version_constraint)) {
                continue;
            }

            $fail(__('Overlaps with the :label build (:range).', [
                'label' => $other->label(),
                'range' => $this->range($other, $value),
            ]));

            return;
        }
    }

    /**
     * The other build's covered range when an existing SPT version satisfies both constraints, otherwise its raw
     * constraint, because the overlap only exists on versions that are not released yet.
     */
    private function range(ModVersionBuild $other, string $value): string
    {
        $sharesExistingVersion = $other->sptVersions->contains(
            fn (SptVersion $version): bool => VersionMatcher::satisfies($version->version, $value),
        );

        $range = $sharesExistingVersion ? $other->rangeLabel() : '';

        return $range !== '' ? $range : $other->spt_version_constraint;
    }
}
