<?php

namespace App\Support;

use App\Enums\SignInProvider;
use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;

/**
 * What signing in with Google and with Apple share (docs/architecture.md §7
 * "Google sign-in" and "Apple sign-in", ADRs 008 and 040): a new account's
 * profile kept for the completion page, and how an account the provider
 * found is let in.
 */
final class SignIn
{
    public const int PENDING_MINUTES = 10;

    /** Keeps a new account's profile, and whether to remember the login, for the completion page. */
    public static function keepPending(Session $session, SignInProfile $profile, bool $remember): void
    {
        $session->put($profile->provider()->pendingKey(), [
            ...$profile->toArray(),
            'remember' => $remember,
            'expires_at' => Date::now()->addMinutes(self::PENDING_MINUTES)->unix(),
        ]);
    }

    /** Whether the pending sign-up was started with «Məni xatırla» ticked (ADR 017). */
    public static function remembersPending(Session $session, SignInProvider $provider): bool
    {
        $pending = $session->get($provider->pendingKey());

        return is_array($pending) && ($pending['remember'] ?? false) === true;
    }

    /** The profile waiting for the completion page; null when there is none or it expired. */
    public static function pending(Session $session, SignInProvider $provider): ?SignInProfile
    {
        $pending = $session->get($provider->pendingKey());
        $expiresAt = is_array($pending) ? ($pending['expires_at'] ?? null) : null;

        if (! is_array($pending) || ! is_int($expiresAt) || $expiresAt < Date::now()->unix()) {
            $session->forget($provider->pendingKey());

            return null;
        }

        return $provider->profileFrom($pending);
    }

    /**
     * Lets an account in as a password login would: one with confirmed
     * two-factor authentication gets Fortify's challenge (as its
     * `RedirectIfTwoFactorAuthenticatable` does), which remembers the login
     * as $remember says; everyone else gets a fresh session, remembered as
     * the page's «Məni xatırla» box said (§7 "Remembered login", ADR 017).
     */
    public static function logIn(Request $request, User $user, bool $remember): RedirectResponse
    {
        if (Features::enabled(Features::twoFactorAuthentication()) && $user->hasEnabledTwoFactorAuthentication()) {
            $request->session()->put([
                'login.id' => $user->getKey(),
                'login.remember' => $remember,
            ]);

            TwoFactorAuthenticationChallenged::dispatch($user);

            return to_route('two-factor.login');
        }

        Auth::guard(Config::string('fortify.guard'))->login($user, $remember);

        $request->session()->regenerate();

        return redirect()->intended(self::home());
    }

    /** Where a login lands: Fortify's `home`, `/start`, which lands by role (ADR 010). */
    public static function home(): string
    {
        return Fortify::redirects('login');
    }
}
