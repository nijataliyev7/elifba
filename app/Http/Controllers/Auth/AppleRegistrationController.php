<?php

namespace App\Http\Controllers\Auth;

use App\Enums\SignInProvider;

/** The completion page of a person who signs up with Apple (ADR 040; `SignInRegistrationController`). */
final class AppleRegistrationController extends SignInRegistrationController
{
    protected function provider(): SignInProvider
    {
        return SignInProvider::Apple;
    }
}
