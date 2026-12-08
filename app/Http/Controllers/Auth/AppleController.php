<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Fortify\LinkSignInAccount;
use App\Enums\SignInProvider;
use App\Models\User;
use App\Support\AppleProfile;
use App\Support\AppleSignIn;
use App\Support\SignInProfile;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The round trips to Apple (docs/architecture.md §7 "Apple sign-in", ADR 040):
 * to sign in or sign up, and to confirm an account without a password that
 * signs in with Apple. Apple posts its answer cross-site, which carries no
 * session: `answer` keeps it and hops to `callback`, a GET that does
 * (decision 5). What happens with the answer is `SignInController`'s,
 * shared with Google.
 */
final class AppleController extends SignInController
{
    /** Sign in or sign up: off to Apple. */
    public function redirect(Request $request): RedirectResponse
    {
        return $this->startLogin($request);
    }

    /** Confirm who the person is with the Apple ID linked to them. */
    public function confirm(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        return $this->startConfirm($request, $user);
    }

    /**
     * Apple's answer, posted by Apple's page. This route runs without the
     * `web` group — no session, cookie, CSRF check or Inertia — so it starts
     * no session that would replace the person's own: it keeps the answer
     * and sends the browser on with a GET, which carries the session.
     */
    public function answer(Request $request): RedirectResponse
    {
        return redirect()->to(route('apple.callback', ['answer' => AppleSignIn::keepAnswer($request)]), 303);
    }

    /** The answer, fetched once by its key, read as Google's is. */
    public function callback(Request $request, LinkSignInAccount $link): RedirectResponse
    {
        // Only the kept answer is read, never a code or a state in the address.
        $request->query->replace(AppleSignIn::pullAnswer($request->query('answer')) ?? []);

        return $this->finish($request, $link);
    }

    protected function provider(): SignInProvider
    {
        return SignInProvider::Apple;
    }

    protected function away(Request $request): RedirectResponse
    {
        return AppleSignIn::provider($request)->redirect();
    }

    protected function readProfile(Request $request): ?SignInProfile
    {
        $user = $request->query('user');

        return AppleProfile::fromApple(
            AppleSignIn::provider($request)->user()->getRaw(),
            is_string($user) ? $user : null,
        );
    }
}
