<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\AccountBannedException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RejectBannedUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && $user->isBanned()) {
            throw new AccountBannedException($user);
        }

        return $next($request);
    }
}
