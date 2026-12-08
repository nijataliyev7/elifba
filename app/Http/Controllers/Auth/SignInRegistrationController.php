<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Fortify\CreateUserFromSignIn;
use App\Enums\SignInProvider;
use App\Exceptions\SignInRefused;
use App\Http\Controllers\Controller;
use App\Support\AppleProfile;
use App\Support\RoomInvitation;
use App\Support\SignIn;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The completion page of a person who signs up with Google (ADR 008) or
 * Apple (ADR 040): the name and the privacy-note agreement registration
 * asks for (§7), before an account exists — one page for both providers
 * (`auth/complete-sign-up`). While a room's invitation is under way (§12
 * "The invitation link (I2)", ADR 033 decision 13) it also asks for the
 * player's sentence, and the account takes the player role with it.
 */
abstract class SignInRegistrationController extends Controller
{
    abstract protected function provider(): SignInProvider;

    public function create(Request $request): Response|RedirectResponse
    {
        $provider = $this->provider();
        $profile = SignIn::pending($request->session(), $provider);

        if ($profile === null) {
            return $this->expired();
        }

        return Inertia::render('auth/complete-sign-up', [
            'provider' => $provider->value,
            'email' => $profile->email,
            'name' => $profile->name,
            'player' => self::invited($request),
            // An Apple relay address («Hide My Email», ADR 040 decision 11): the page says so.
            'relay' => $profile instanceof AppleProfile && $profile->relayed(),
        ]);
    }

    public function store(Request $request, CreateUserFromSignIn $create): RedirectResponse
    {
        $provider = $this->provider();
        $profile = SignIn::pending($request->session(), $provider);

        if ($profile === null) {
            return $this->expired();
        }

        try {
            $user = $create->create($profile, $request->only(['name', 'terms', 'agreement']), self::invited($request));
        } catch (SignInRefused $refused) {
            $request->session()->forget($provider->pendingKey());

            return to_route('login')->withErrors([$provider->value => __($refused->reason)]);
        }

        // The «Məni xatırla» box of the page the person came from (ADR 017).
        $remember = SignIn::remembersPending($request->session(), $provider);

        $request->session()->forget($provider->pendingKey());

        event(new Registered($user));

        return SignIn::logIn($request, $user, $remember);
    }

    /** The person changed their mind: the provider's name and address leave the session. */
    public function destroy(Request $request): RedirectResponse
    {
        $request->session()->forget($this->provider()->pendingKey());

        return to_route('login');
    }

    /** Whether a room's link opened by hand waits at the end of this sign-up (the switch on). */
    private static function invited(Request $request): bool
    {
        return RoomInvitation::pending($request) !== null;
    }

    private function expired(): RedirectResponse
    {
        $provider = $this->provider();

        return to_route('login')->withErrors([$provider->value => __($provider->message('expired'))]);
    }
}
