<?php

use App\Http\Controllers\Auth\AppleController;
use App\Http\Controllers\Auth\AppleRegistrationController;
use App\Http\Controllers\Auth\GoogleController;
use App\Http\Controllers\Auth\GoogleRegistrationController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Middleware\EnsureAppleSignInIsEnabled;
use App\Http\Middleware\EnsureGoogleSignInIsEnabled;
use Illuminate\Support\Facades\Route;

// Google sign-in for teachers (docs/architecture.md §7 "Google sign-in",
// ADR 008). The routes always exist, so Wayfinder generates them everywhere;
// without GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET they answer 404.
Route::middleware([EnsureGoogleSignInIsEnabled::class, 'throttle:google'])
    ->prefix('auth/google')
    ->name('google.')
    ->group(function () {
        Route::middleware('guest')->group(function () {
            Route::get('redirect', [GoogleController::class, 'redirect'])->name('redirect');
            Route::get('register', [GoogleRegistrationController::class, 'create'])->name('register');
            Route::post('register', [GoogleRegistrationController::class, 'store'])->name('register.store');
            Route::delete('register', [GoogleRegistrationController::class, 'destroy'])->name('register.destroy');
        });

        Route::get('confirm', [GoogleController::class, 'confirm'])->middleware('auth')->name('confirm');

        // Both round trips come back here; the session says which one it was.
        Route::get('callback', [GoogleController::class, 'callback'])->name('callback');
    });

// Sign in with Apple (docs/architecture.md §7 "Apple sign-in", ADR 040), the
// same round trips as Google's. Without the four APPLE_* values they answer
// 404. Apple posts its answer cross-site, which carries no `lax` session
// cookie: the POST runs without the `web` group — no session that would
// replace the person's own, no cookie, CSRF check or Inertia — keeps the
// answer and hops to the GET, which carries the session (decision 5).
Route::middleware([EnsureAppleSignInIsEnabled::class, 'throttle:apple'])
    ->prefix('auth/apple')
    ->name('apple.')
    ->group(function () {
        Route::middleware('guest')->group(function () {
            Route::get('redirect', [AppleController::class, 'redirect'])->name('redirect');
            Route::get('register', [AppleRegistrationController::class, 'create'])->name('register');
            Route::post('register', [AppleRegistrationController::class, 'store'])->name('register.store');
            Route::delete('register', [AppleRegistrationController::class, 'destroy'])->name('register.destroy');
        });

        Route::get('confirm', [AppleController::class, 'confirm'])->middleware('auth')->name('confirm');

        Route::post('callback', [AppleController::class, 'answer'])->withoutMiddleware('web')->name('answer');

        // Both round trips come back here; the session says which one it was.
        Route::get('callback', [AppleController::class, 'callback'])->name('callback');
    });

// «Çıxış» ends this browser's login only (docs/architecture.md §7
// "Remembered login", ADR 017). These routes load after Fortify's, so this
// one replaces Fortify's `POST /logout` and its name.
Route::post('logout', LogoutController::class)->middleware('auth')->name('logout');
