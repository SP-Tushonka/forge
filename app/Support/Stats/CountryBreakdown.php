<?php

declare(strict_types=1);

namespace App\Support\Stats;

use Illuminate\Support\Str;
use Locale;

/**
 * Turns download totals per country code into the rows of a countries panel.
 *
 * @phpstan-type Country array{code: string, label: string, downloads: int, share: float}
 */
final class CountryBreakdown
{
    /**
     * Countries under this are only ever counted inside "Other", never named, so a small mod's or addon's page can't
     * point at a single person.
     */
    public const int MIN_DOWNLOADS = 10;

    private const int TOP_COUNTRIES = 10;

    /**
     * @param  array<string, int>  $totals  Country code => downloads.
     * @return list<Country>
     */
    public function from(array $totals): array
    {
        $grand = array_sum($totals);

        if ($grand === 0) {
            return [];
        }

        $unknown = $totals[DownloadStatsCollector::UNKNOWN_COUNTRY] ?? 0;
        unset($totals[DownloadStatsCollector::UNKNOWN_COUNTRY]);
        arsort($totals);

        $countries = [];
        $otherDownloads = 0;
        $otherCountries = 0;

        foreach ($totals as $code => $downloads) {
            if (count($countries) < self::TOP_COUNTRIES && $downloads >= self::MIN_DOWNLOADS) {
                $countries[] = $this->country((string) $code, $this->countryName((string) $code), $downloads, $grand);

                continue;
            }

            $otherDownloads += $downloads;
            $otherCountries++;
        }

        if ($otherCountries > 0) {
            $label = sprintf('Other (%d %s)', $otherCountries, Str::plural('country', $otherCountries));
            $countries[] = $this->country('other', $label, $otherDownloads, $grand);
        }

        if ($unknown > 0) {
            $countries[] = $this->country('unknown', 'Unknown', $unknown, $grand);
        }

        return $countries;
    }

    /**
     * @return Country
     */
    private function country(string $code, string $label, int $downloads, int $grand): array
    {
        return ['code' => $code, 'label' => $label, 'downloads' => $downloads, 'share' => round($downloads / $grand * 100, 1)];
    }

    private function countryName(string $code): string
    {
        $name = Locale::getDisplayRegion('-'.$code, 'en');

        return is_string($name) && $name !== '' ? $name : $code;
    }
}
