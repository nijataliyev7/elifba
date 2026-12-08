<?php

namespace App\Http\Middleware;

use App\Support\AppleSignIn;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Apple sign-in routes are not there unless the operator configured a
 * Services ID and its key (ADR 040 decision 2): they always exist for
 * Wayfinder, but answer 404.
 */
final class EnsureAppleSignInIsEnabled
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(AppleSignIn::enabled(), 404);

        return $next($request);
    }
}
