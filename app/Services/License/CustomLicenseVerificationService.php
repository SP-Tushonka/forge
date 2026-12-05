<?php

declare(strict_types=1);

namespace App\Services\License;

use App\Enums\ClaimVerificationMethod;
use App\Models\Mod;
use App\Models\User;
use App\Support\ClaimRepositoryUrl;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Proves the custom license option by finding a non empty license file at the root of every repository a mod lists
 */
final readonly class CustomLicenseVerificationService
{
    /**
     * Deliberately vague, so a failure gives nothing away about which repository or branch was checked.
     */
    public const string FAILURE_MESSAGE = 'There was an error verifying your LICENSE.md file';

    /**
     * Free for other licenses, the full throttled check for custom.
     */
    public function permitsPublishing(Mod $mod, User $user): bool
    {
        if ($mod->license?->isCustom() !== true) {
            return true;
        }

        /** @var list<string> $urls */
        $urls = $mod->sourceCodeLinks->pluck('url')->values()->all();

        return $this->passes($urls, $user);
    }

    /**
     * @param  list<string>  $urls  Every source code link on the mod.
     */
    public function passes(array $urls, User $user): bool
    {
        if ($urls === [] || count($urls) > config()->integer('custom-license.max_links', 4)) {
            return false;
        }

        $key = 'custom-license:'.$user->id;

        if (RateLimiter::tooManyAttempts($key, config()->integer('custom-license.max_attempts', 10))) {
            return false;
        }

        RateLimiter::hit($key, config()->integer('custom-license.decay_seconds', 3600));

        return $this->verify($urls) === true;
    }

    /**
     * For the scheduled reaudit, without the per-user limiter. Only a definite absence counts: a repository that
     * could not be checked is left alone until the next run, so a network blip never unpublishes a mod.
     *
     * @param  list<string>  $urls  Every source code link on the mod.
     */
    public function isMissing(array $urls): bool
    {
        if ($urls === [] || count($urls) > config()->integer('custom-license.max_links', 4)) {
            return true;
        }

        return $this->verify($urls) === false;
    }

    /**
     * True when every repository has the file, false when one definitely lacks it, null when one could not be checked.
     *
     * @param  list<string>  $urls
     */
    private function verify(array $urls): ?bool
    {
        $deadline = microtime(true) + config()->integer('custom-license.total_timeout', 30);
        $unchecked = false;

        foreach ($urls as $url) {
            $present = $this->licensePresentAt($url, $deadline);

            if ($present === false) {
                return false;
            }

            $unchecked = $unchecked || $present === null;
        }

        return $unchecked ? null : true;
    }

    /**
     * Check a single repository on any of the configured branches
     */
    private function licensePresentAt(string $url, float $deadline): ?bool
    {
        $method = ClaimRepositoryUrl::methodFor($url);

        if ($method !== ClaimVerificationMethod::GitHub && $method !== ClaimVerificationMethod::GitLab) {
            return false;
        }

        $unchecked = false;

        foreach (ClaimRepositoryUrl::candidates($url, config()->string('custom-license.file_name', 'LICENSE.md')) as $candidate) {
            if (microtime(true) >= $deadline) {
                Log::warning('Licence check ran out of time', ['url' => $candidate]);

                return null;
            }

            $present = $this->hasContent($candidate);

            if ($present === true) {
                return true;
            }

            $unchecked = $unchecked || $present === null;
        }

        return $unchecked ? null : false;
    }

    /**
     * True when the file carries licence text, false when the host says it is missing (404) or it is blank, and null
     * for any other outcome, since a timeout, rate limit or server error says nothing about the repository.
     */
    private function hasContent(string $url): ?bool
    {
        try {
            $response = Http::connectTimeout(config()->integer('custom-license.connect_timeout', 5))
                ->timeout(config()->integer('custom-license.timeout', 15))
                ->withUserAgent(config()->string('verification.user_agent'))
                ->withoutRedirecting()
                ->withOptions(['stream' => true])
                ->get($url);
        } catch (Throwable $throwable) {
            Log::warning('Licence file fetch failed', ['url' => $url, 'error' => $throwable->getMessage()]);

            return null;
        }

        // GitLab answers a deleted or private project with a redirect to its sign-in page rather than a 404.
        if ($response->notFound() || parse_url((string) $response->header('Location'), PHP_URL_PATH) === '/users/sign_in') {
            return false;
        }

        if (! $response->successful()) {
            Log::warning('Licence file host gave no answer', ['url' => $url, 'status' => $response->status()]);

            return null;
        }

        try {
            $body = $response->toPsrResponse()->getBody()->read(config()->integer('custom-license.max_response_bytes', 65536));
        } catch (Throwable $throwable) {
            Log::warning('Licence file read failed', ['url' => $url, 'error' => $throwable->getMessage()]);

            return null;
        }

        return mb_trim($body) !== '';
    }
}
