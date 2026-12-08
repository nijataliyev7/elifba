<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Models\User;
use App\Support\AppleSignIn;
use App\Support\GoogleSignIn;
use App\Support\RoomInvitation;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'status' => $request->session()->get('status'),
            'googleSignIn' => GoogleSignIn::enabled(),
            'appleSignIn' => AppleSignIn::enabled(),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/reset-password', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/forgot-password', [
            'status' => $request->session()->get('status'),
        ]));

        // `game`: a room's link opened by hand waits behind the confirmation
        // (§12 "The invitation link (I2)", ADR 033 decision 14).
        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/verify-email', [
            'status' => $request->session()->get('status'),
            'game' => RoomInvitation::pending($request) !== null,
        ]));

        Fortify::registerView(fn () => Inertia::render('auth/register', [
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            'googleSignIn' => GoogleSignIn::enabled(),
            'appleSignIn' => AppleSignIn::enabled(),
        ]));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/two-factor-challenge'));

        // An account made with Google or Apple may have no password: it
        // confirms with the provider instead (ADRs 008 and 040).
        Fortify::confirmPasswordView(function (Request $request) {
            $user = $request->user();

            return Inertia::render('auth/confirm-password', [
                'hasPassword' => ! $user instanceof User || $user->password !== null,
                'canConfirmWithGoogle' => $user instanceof User && GoogleSignIn::canConfirm($user),
                'canConfirmWithApple' => $user instanceof User && AppleSignIn::canConfirm($user),
            ]);
        });
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        // Google sign-in (ADR 008): per address, as a school shares one.
        RateLimiter::for('google', function (Request $request) {
            return Limit::perMinute(30)->by('google|'.$request->ip());
        });

        // Sign in with Apple, as Google (ADR 040 decision 13).
        RateLimiter::for('apple', function (Request $request) {
            return Limit::perMinute(30)->by('apple|'.$request->ip());
        });
    }
}
