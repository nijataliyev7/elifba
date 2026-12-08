<?php

namespace App\Support;

use App\Enums\SignInProvider;

/**
 * What a provider says about the account a person signed in with (ADRs 008
 * and 040): its account id, the address (lower-cased), a name (may be empty)
 * and whether the provider verified the address. Only `id` is ever stored
 * on the account; the rest is used once, at sign-in.
 */
interface SignInProfile
{
    public string $id { get; }

    public string $email { get; }

    public string $name { get; }

    public bool $emailVerified { get; }

    public function provider(): SignInProvider;

    /**
     * Whether the provider vouches that whoever holds this account holds the
     * address now, not only when it was verified once.
     */
    public function vouchesForAddress(): bool;

    /**
     * The profile as the session keeps it until the completion page.
     *
     * @return array<string, string|bool|null>
     */
    public function toArray(): array;
}
