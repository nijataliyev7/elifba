<?php

namespace App\Support;

use App\Enums\SignInProvider;
use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Laravel\Socialite\Two\GoogleProvider;

/**
 * Google sign-in (docs/architecture.md §7 "Google sign-in", ADR 008): whether
 * it is on, the Google client and the session keys of a round trip. What it
 * shares with Apple sign-in — the pending profile, the login — is `SignIn`
 * (ADR 040 decision 9).
 */
final class GoogleSignIn
{
    /**
     * What the round trip to Google is for: `['for' => 'login', 'remember' => bool]`
     * (the page's «Məni xatırla» box, ADR 017) or `['for' => 'confirm', 'user' => id]`.
     */
    public const string INTENT = 'google.intent';

    /** A new account's Google profile and «Məni xatırla» choice, kept until the completion page. */
    public const string PENDING = 'google.pending';

    public const int PENDING_MINUTES = SignIn::PENDING_MINUTES;

    /** On only when the operator set both halves of an OAuth client. */
    public static function enabled(): bool
    {
        return filled(Config::get('services.google.client_id'))
            && filled(Config::get('services.google.client_secret'));
    }

    /**
     * Google's OAuth client for this request: the scopes `openid email profile`,
     * Google's account chooser (school browsers are shared) and PKCE. The
     * redirect URI is the configured path on the host the teacher used. Built
     * per request rather than through Socialite's manager, which would keep
     * the first request it saw.
     */
    public static function provider(Request $request): GoogleProvider
    {
        return (new GoogleProvider(
            $request,
            Config::string('services.google.client_id'),
            Config::string('services.google.client_secret'),
            url(Config::string('services.google.redirect')),
            Config::array('services.google.guzzle', []),
        ))
            ->setScopes(['openid', 'email', 'profile'])
            ->with(['prompt' => 'select_account'])
            ->enablePKCE();
    }

    /** Whether the account confirms who it is with Google (`SignInProvider::canConfirm()`). */
    public static function canConfirm(User $user): bool
    {
        return SignInProvider::Google->canConfirm($user);
    }

    /** Keeps a new account's Google profile for the completion page (`SignIn::keepPending()`). */
    public static function keepPending(Session $session, GoogleProfile $profile, bool $remember): void
    {
        SignIn::keepPending($session, $profile, $remember);
    }
}
