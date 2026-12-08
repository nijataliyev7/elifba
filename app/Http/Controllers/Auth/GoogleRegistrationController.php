<?php

namespace App\Http\Controllers\Auth;

use App\Enums\SignInProvider;

/** The completion page of a person who signs up with Google (ADR 008; `SignInRegistrationController`). */
final class GoogleRegistrationController extends SignInRegistrationController
{
    protected function provider(): SignInProvider
    {
        return SignInProvider::Google;
    }
}
