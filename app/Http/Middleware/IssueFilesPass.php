<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Uri;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives every browser a signed pass for the images on the files host, where a Cloudflare rule blocks requests without
 * one. The cookie name, the value format and the lifetime must match that rule.
 */
final class IssueFilesPass
{
    public const string COOKIE = 'spt_files';

    private const int LIFETIME_MINUTES = 24 * 60;

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $secret = config('services.cloudflare.files_pass_secret');

        if (is_string($secret) && $secret !== '') {
            $response->headers->setCookie(Cookie::make(
                self::COOKIE,
                $this->signedPass($secret),
                self::LIFETIME_MINUTES,
                domain: Uri::of(config()->string('app.url'))->host(),
                secure: true,
                sameSite: 'lax',
            ));
        }

        return $response;
    }

    /**
     * The format Cloudflare's is_timed_hmac_valid_v0() reads with its URL-safe flag: message, timestamp, dash, MAC.
     */
    private function signedPass(string $secret): string
    {
        $message = 'files'.now()->getTimestamp();
        $mac = base64_encode(hash_hmac('sha256', $message, $secret, true));

        return $message.'-'.mb_rtrim(strtr($mac, '+/', '-_'), '=');
    }
}
