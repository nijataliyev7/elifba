<?php

namespace App\Http\Requests\Settings;

use App\Concerns\ProfileValidationRules;
use App\Enums\SignInProvider;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ProfileUpdateRequest extends FormRequest
{
    use ProfileValidationRules;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        // The route sits behind `auth`; a missing user is a wiring mistake, not a validation case.
        $user = $this->user() ?? throw new AuthenticationException;

        return $this->profileRules($user->id);
    }

    /**
     * Changing the address unlinks Google and Apple (ADR 008 decision 7, ADR
     * 040 decision 9): an account that signs in only with them sets a
     * password first, or it would be locked out.
     *
     * @return array<int, Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $user = $this->user() ?? throw new AuthenticationException;

                if ($user->password === null && $this->input('email') !== $user->email) {
                    $validator->errors()->add('email', __(SignInProvider::of($user) === SignInProvider::Apple
                        ? 'settings.profile.set_password_first_apple'
                        : 'settings.profile.set_password_first'));
                }
            },
        ];
    }
}
