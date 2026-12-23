<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\AccountBannedException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RejectBannedUser
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('logout')) {
            return $next($request);
        }

        $user = $request->user();

        throw_if($user !== null && $user->isBanned(), AccountBannedException::class, $user);

        return $next($request);
    }
}
