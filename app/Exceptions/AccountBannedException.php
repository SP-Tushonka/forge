<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Models\User;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class AccountBannedException extends HttpException
{
    public function __construct(private readonly User $user)
    {
        parent::__construct(403, 'Your account is banned.');
    }

    public function render(): Response
    {
        return response()->view('errors.account-banned', ['ban' => $this->user->banInForce()], 403);
    }
}
