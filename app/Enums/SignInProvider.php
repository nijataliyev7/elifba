<?php

namespace App\Enums;

use App\Models\User;
use App\Support\AppleProfile;
use App\Support\AppleSignIn;
use App\Support\GoogleProfile;
use App\Support\GoogleSignIn;
use App\Support\SignInProfile;

/**
 * The accounts a person may sign in with besides a password
 * (docs/architecture.md §7 "Google sign-in" and "Apple sign-in", ADRs 008
 * and 040): one flow, a provider each. The value names the `users` column
 * (`{value}_id`), the session keys (`{value}.intent`, `{value}.pending`),
 * the routes (`{value}.*`), the error bag and the translations
 * (`auth.{value}.*`).
 */
enum SignInProvider: string
{
    case Google = 'google';
    case Apple = 'apple';

    /** Whether this instance offers it: the operator configured it. */
    public function enabled(): bool
    {
        return match ($this) {
            self::Google => GoogleSignIn::enabled(),
            self::Apple => AppleSignIn::enabled(),
        };
    }

    /** The `users` column that holds the provider's account id. */
    public function column(): string
    {
        return $this->value.'_id';
    }

    /** The provider's name, as logs and the interface write it. */
    public function label(): string
    {
        return match ($this) {
            self::Google => 'Google',
            self::Apple => 'Apple',
        };
    }

    /** What a round trip is for (`['for' => 'login', 'remember' => bool]` or `['for' => 'confirm', 'user' => id]`). */
    public function intentKey(): string
    {
        return $this->value.'.intent';
    }

    /** A new account's profile and «Məni xatırla», kept until the completion page. */
    public function pendingKey(): string
    {
        return $this->value.'.pending';
    }

    /** A translation key of the provider's own messages, `auth.{value}.{key}`. */
    public function message(string $key): string
    {
        return "auth.{$this->value}.{$key}";
    }

    /** The account id the account holds for this provider; null when not linked. */
    public function accountOf(User $user): ?string
    {
        return match ($this) {
            self::Google => $user->google_id,
            self::Apple => $user->apple_id,
        };
    }

    /**
     * Whether the account confirms who it is with this provider: only an
     * account linked to it that has no password. With a password, the
     * password stays the proof — a session left open with the provider on a
     * shared computer must not stand in for it (ADR 008 decision 8).
     */
    public function canConfirm(User $user): bool
    {
        return $this->enabled() && $this->accountOf($user) !== null && $user->password === null;
    }

    /**
     * The profile the session kept for the completion page (`toArray()`); null when it is not one.
     *
     * @param  array<mixed>  $data
     */
    public function profileFrom(array $data): ?SignInProfile
    {
        return match ($this) {
            self::Google => GoogleProfile::fromArray($data),
            self::Apple => AppleProfile::fromArray($data),
        };
    }

    /**
     * The provider an account without a password signs in with, for its
     * messages: Google when it is linked to Google, else Apple; null when
     * it has a password or no link.
     */
    public static function of(User $user): ?self
    {
        if ($user->password !== null) {
            return null;
        }

        foreach (self::cases() as $provider) {
            if ($provider->accountOf($user) !== null) {
                return $provider;
            }
        }

        return null;
    }
}
