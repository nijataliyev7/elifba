<?php

namespace App\Http\Requests\Settings;

use App\Concerns\PasswordValidationRules;
use App\Enums\SignInProvider;
use App\Models\User;
use App\Support\PasswordConfirmation;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ProfileDeleteRequest extends FormRequest
{
    use PasswordValidationRules;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        // Without a password (signed up with Google or Apple), a fresh
        // confirmation with the provider stands in for it, checked below
        // (ADRs 008 and 040).
        if ($this->withoutPassword()) {
            return [];
        }

        return [
            'password' => $this->currentPasswordRules(),
        ];
    }

    /** @return array<int, Closure(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->withoutPassword() && ! PasswordConfirmation::isRecent($this)) {
                    $validator->errors()->add('password', __((SignInProvider::of($this->signedIn()) ?? SignInProvider::Google)->message('confirm_first')));
                }
            },
        ];
    }

    private function withoutPassword(): bool
    {
        return $this->signedIn()->password === null;
    }

    private function signedIn(): User
    {
        // The route sits behind `auth`; a missing user is a wiring mistake, not a validation case.
        return $this->user() ?? throw new AuthenticationException;
    }
}
