<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\VerificationInterruptedException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Sleep;

/**
 * Asks VirusTotal's API whether it has a scan. The free key allows 4 requests a minute and 500 a day.
 */
final readonly class VirusTotalService
{
    private const string RATE_LIMIT_KEY = 'virustotal-api';

    private const int REQUESTS_PER_MINUTE = 4;

    public function isConfigured(): bool
    {
        return $this->apiKey() !== '';
    }

    /**
     * Whether VirusTotal has a scan of the file with this hash.
     *
     * @throws VerificationInterruptedException when VirusTotal can't answer, for example once the daily requests are used up
     */
    public function hasScan(string $sha256): bool
    {
        // Only a found scan is remembered: a missing one can be added at any time.
        $cacheKey = 'virustotal:scan:'.$sha256;

        if (Cache::has($cacheKey)) {
            return true;
        }

        while (RateLimiter::tooManyAttempts(self::RATE_LIMIT_KEY, self::REQUESTS_PER_MINUTE)) {
            Sleep::for(max(1, RateLimiter::availableIn(self::RATE_LIMIT_KEY)))->seconds();
        }

        RateLimiter::increment(self::RATE_LIMIT_KEY);

        try {
            $response = Http::connectTimeout(10)
                ->timeout(30)
                ->withHeaders(['x-apikey' => $this->apiKey()])
                ->get('https://www.virustotal.com/api/v3/files/'.$sha256);
        } catch (ConnectionException $connectionException) {
            throw new VerificationInterruptedException('VirusTotal could not be reached', previous: $connectionException);
        }

        if ($response->notFound()) {
            return false;
        }

        throw_unless($response->ok(), VerificationInterruptedException::class, 'VirusTotal answered HTTP '.$response->status());

        Cache::put($cacheKey, true, now()->addDays(30));

        return true;
    }

    private function apiKey(): string
    {
        return config()->string('services.virustotal.api_key', '');
    }
}
