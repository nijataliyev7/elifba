<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Fortify\LinkSignInAccount;
use App\Enums\SignInProvider;
use App\Exceptions\SignInRefused;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\SignIn;
use App\Support\SignInProfile;
use DomainException;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Two\InvalidStateException;
use UnexpectedValueException;

/**
 * The round trips to Google or Apple (docs/architecture.md §7 "Google
 * sign-in" and "Apple sign-in", ADRs 008 and 040): to sign in or sign up,
 * and to confirm an account without a password. The provider's own part —
 * where the browser goes, how the answer is read — is the subclass's; what
 * happens with the answer is the same for both (ADR 040 decision 9). One
 * callback serves both round trips; the intent the redirect left in the
 * session says which.
 */
abstract class SignInController extends Controller
{
    abstract protected function provider(): SignInProvider;

    /** Off to the provider, with Socialite's `state` in the session. */
    abstract protected function away(Request $request): RedirectResponse;

    /**
     * The person the provider answered for; null when the answer names no
     * account or address.
     *
     * @throws InvalidStateException|GuzzleException|UnexpectedValueException|DomainException
     */
    abstract protected function readProfile(Request $request): ?SignInProfile;

    /**
     * Sign in or sign up. The page's «Məni xatırla» box comes as
     * `remember=1|0`; a link without it is not remembered (ADR 017).
     */
    protected function startLogin(Request $request): RedirectResponse
    {
        $request->session()->put($this->provider()->intentKey(), ['for' => 'login', 'remember' => $request->boolean('remember')]);

        return $this->away($request);
    }

    /** Confirm who the person is with the provider's account linked to them. */
    protected function startConfirm(Request $request, User $user): RedirectResponse
    {
        $provider = $this->provider();

        if ($provider->accountOf($user) === null) {
            return $this->failed('password.confirm', 'not_linked');
        }

        // With a password, the password is the proof (SignInProvider::canConfirm).
        if (! $provider->canConfirm($user)) {
            return to_route('password.confirm');
        }

        $request->session()->put($provider->intentKey(), ['for' => 'confirm', 'user' => $user->id]);

        return $this->away($request);
    }

    /** The provider's answer. */
    protected function finish(Request $request, LinkSignInAccount $link): RedirectResponse
    {
        $provider = $this->provider();
        $intent = $request->session()->pull($provider->intentKey());
        $for = is_array($intent) ? ($intent['for'] ?? null) : null;

        // No round trip started here, in this session: nothing to finish.
        if (! is_array($intent) || ! in_array($for, ['login', 'confirm'], true)) {
            return $this->failed('login', 'failed');
        }

        [$back, $failed, $cancelled] = $for === 'confirm'
            ? ['password.confirm', 'confirm_failed', 'confirm_cancelled']
            : ['login', 'failed', 'cancelled'];

        // The person closed the provider's page or said no.
        if ($request->filled('error')) {
            $request->session()->forget(['state', 'code_verifier']);

            return $this->failed($back, $cancelled);
        }

        try {
            // Socialite checks the OAuth `state` against the session first.
            $profile = $this->readProfile($request);
        } catch (InvalidStateException|GuzzleException|UnexpectedValueException|DomainException $exception) {
            Log::notice("{$provider->label()} sign-in failed", ['reason' => $exception::class]);

            return $this->failed($back, $failed);
        }

        if ($profile === null) {
            return $this->failed($back, $failed);
        }

        return $for === 'confirm'
            ? $this->confirmed($request, $intent['user'] ?? null, $profile)
            : $this->signIn($request, $profile, $link, ($intent['remember'] ?? false) === true);
    }

    private function signIn(Request $request, SignInProfile $profile, LinkSignInAccount $link, bool $remember): RedirectResponse
    {
        // Signed in meanwhile, in another tab: nothing to change.
        if ($request->user() !== null) {
            return redirect()->intended(SignIn::home());
        }

        try {
            $user = $link->handle($profile);
        } catch (SignInRefused $refused) {
            return to_route('login')->withErrors([$this->provider()->value => __($refused->reason)]);
        }

        if ($user === null) {
            SignIn::keepPending($request->session(), $profile, $remember);

            return to_route($this->provider()->value.'.register');
        }

        return SignIn::logIn($request, $user, $remember);
    }

    private function confirmed(Request $request, mixed $userId, SignInProfile $profile): RedirectResponse
    {
        $user = $request->user();

        // Logged out, or another account logged in, since the round trip began.
        if (! $user instanceof User || $user->id !== $userId) {
            return to_route('login');
        }

        $linked = $this->provider()->accountOf($user);

        if ($linked === null || ! hash_equals($linked, $profile->id)) {
            return $this->failed('password.confirm', 'wrong_account');
        }

        $request->session()->passwordConfirmed();

        return redirect()->intended(route('profile.edit'));
    }

    /** Back to $route with the provider's message `auth.{provider}.{$key}` under its own error. */
    protected function failed(string $route, string $key): RedirectResponse
    {
        $provider = $this->provider();

        return to_route($route)->withErrors([$provider->value => __($provider->message($key))]);
    }
}
