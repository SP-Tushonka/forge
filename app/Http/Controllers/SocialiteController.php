<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\BannedEmailException;
use App\Exceptions\DiscordLinkRefusedException;
use App\Exceptions\RegistrationsClosedException;
use App\Models\User;
use App\Services\DiscordLinkService;
use App\Services\SocialiteService;
use App\Support\Discord\DiscordIdentity;
use Exception;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirectResponse;

final class SocialiteController extends Controller
{
    /**
     * The providers that are supported.
     *
     * @var array<int, string>
     */
    private array $providers = ['discord'];

    public function __construct(
        private readonly SocialiteService $socialiteService,
        private readonly DiscordLinkService $discordLinkService,
    ) {}

    /**
     * Redirect the user to the provider's authentication page.
     */
    public function redirect(string $provider): SymfonyRedirectResponse
    {
        if (! in_array($provider, $this->providers)) {
            return to_route('login')->withErrors(__('Unsupported OAuth provider.'));
        }

        session()->forget(DiscordLinkService::INTENT);

        /** @var AbstractProvider $socialiteProvider */
        $socialiteProvider = Socialite::driver($provider);

        return $socialiteProvider->scopes(['identify', 'email'])->redirect();
    }

    /**
     * Start linking a Discord account to the signed-in member.
     */
    public function link(Request $request): SymfonyRedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->oAuthConnections()->where('provider', 'discord')->exists()) {
            $this->discordLinkService->flashStatus('danger', DiscordLinkService::ACCOUNT_HAS_DISCORD);

            return redirect($this->profileUrl());
        }

        $return = $request->query('return');
        $sameSite = is_string($return) && str_starts_with($return, mb_rtrim(url('/'), '/').'/');

        session()->put(DiscordLinkService::INTENT, [
            'user_id' => $user->getKey(),
            'return' => $sameSite ? $return : null,
        ]);

        /** @var AbstractProvider $socialiteProvider */
        $socialiteProvider = Socialite::driver('discord');

        return $socialiteProvider->scopes(['identify', 'email'])->redirect();
    }

    /**
     * Obtain the user information from the provider.
     */
    public function callback(string $provider): RedirectResponse
    {
        if (! in_array($provider, $this->providers)) {
            return to_route('login')->withErrors(__('Unsupported OAuth provider.'));
        }

        /** @var array{user_id: int|string, return?: string|null}|null $intent */
        $intent = session()->pull(DiscordLinkService::INTENT);

        if (is_array($intent) && Auth::id() !== null && $intent['user_id'] === Auth::id()) {
            return $this->completeLink($provider, $intent['return'] ?? null);
        }

        try {
            $providerUser = Socialite::driver($provider)->user();
        } catch (Exception) {
            return to_route('login')->withErrors('Unable to login using '.$provider.'. Please try again.');
        }

        try {
            $user = $this->socialiteService->findOrCreateUser($provider, $providerUser);
        } catch (RegistrationsClosedException|BannedEmailException $exception) {
            return to_route('login')->withErrors($exception->getMessage());
        }

        if (! $user instanceof User) {
            return to_route('login')
                ->withErrors('Unable to retrieve email from Discord. Please ensure your Discord account has a verified email address and you have granted email access permission.');
        }

        Auth::login($user, remember: true);

        // Honour `redirect()->guest()`'s intended-URL session so OAuth flows that started at `/oauth/authorize` (and
        // bounced the unauthenticated user through Discord) land back on the authorization screen with their query
        // params intact. Falls back to the dashboard for plain logins. See ADR 0001.
        return redirect()->intended(route('dashboard'));
    }

    private function completeLink(string $provider, ?string $return): RedirectResponse
    {
        /** @var User $user */
        $user = Auth::user();

        try {
            $identity = DiscordIdentity::fromProviderUser(Socialite::driver($provider)->user());
        } catch (Exception) {
            $this->discordLinkService->flashStatus('danger', DiscordLinkService::FAILED);

            return redirect($this->profileUrl());
        }

        $refusal = $this->discordLinkService->refusal($user, $identity);

        if ($refusal !== null) {
            $this->discordLinkService->flashStatus('danger', $refusal);

            return redirect($this->profileUrl());
        }

        if (! $this->discordLinkService->emailMatches($user, $identity)) {
            $this->discordLinkService->storePending($user, $identity, $return);

            return redirect($this->profileUrl());
        }

        try {
            $this->discordLinkService->link($user, $identity);
        } catch (DiscordLinkRefusedException $discordLinkRefusedException) {
            $this->discordLinkService->flashStatus('danger', $discordLinkRefusedException->getMessage());

            return redirect($this->profileUrl());
        }

        $this->discordLinkService->flashStatus('success', DiscordLinkService::LINKED);

        return redirect($return ?? $this->profileUrl());
    }

    private function profileUrl(): string
    {
        return route('profile.show').'#connected-accounts';
    }
}
