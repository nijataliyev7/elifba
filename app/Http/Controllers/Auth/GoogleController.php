<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Fortify\LinkSignInAccount;
use App\Enums\SignInProvider;
use App\Models\User;
use App\Support\GoogleProfile;
use App\Support\GoogleSignIn;
use App\Support\SignInProfile;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The round trips to Google (docs/architecture.md §7 "Google sign-in",
 * ADR 008): to sign in or sign up, and to confirm the password of an
 * account that signs in with Google. What happens with the answer is
 * `SignInController`'s, shared with Apple (ADR 040 decision 9).
 */
final class GoogleController extends SignInController
{
    /** Sign in or sign up: off to Google's account chooser. */
    public function redirect(Request $request): RedirectResponse
    {
        return $this->startLogin($request);
    }

    /** Confirm who the person is with the Google account linked to them. */
    public function confirm(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        return $this->startConfirm($request, $user);
    }

    /** Google's answer. */
    public function callback(Request $request, LinkSignInAccount $link): RedirectResponse
    {
        return $this->finish($request, $link);
    }

    protected function provider(): SignInProvider
    {
        return SignInProvider::Google;
    }

    protected function away(Request $request): RedirectResponse
    {
        return GoogleSignIn::provider($request)->redirect();
    }

    protected function readProfile(Request $request): ?SignInProfile
    {
        return GoogleProfile::fromGoogle(GoogleSignIn::provider($request)->user());
    }
}
