<?php

namespace App\Support;

use App\Enums\SignInProvider;
use Illuminate\Support\Str;

/**
 * What Apple says about the Apple ID a person signed in with (ADR 040): its
 * `sub`, the address and whether Apple verified it, from the `id_token`; and
 * the name, which Apple sends only on the first authorisation, in the
 * answer's unsigned `user` field (decision 8). Only `id` is ever stored.
 */
final readonly class AppleProfile implements SignInProfile
{
    /**
     * The domains whose addresses Apple holds for as long as the Apple ID
     * lasts: its own mail and the «Hide My Email» relay (decision 7).
     */
    public const array APPLE_DOMAINS = ['icloud.com', 'me.com', 'mac.com', self::RELAY_DOMAIN];

    /** «Hide My Email»: an address that stands for the person's own (decision 11). */
    public const string RELAY_DOMAIN = 'privaterelay.appleid.com';

    public function __construct(
        public string $id,
        public string $email,
        public string $name,
        public bool $emailVerified,
    ) {}

    public function provider(): SignInProvider
    {
        return SignInProvider::Apple;
    }

    /**
     * Whether Apple vouches that whoever holds this Apple ID holds the
     * address: a verified address on Apple's mail or its relay. Any other
     * address Apple verified once, when it was added to the Apple ID, and it
     * may have changed hands since.
     */
    public function vouchesForAddress(): bool
    {
        return $this->emailVerified
            && in_array(Str::afterLast($this->email, '@'), self::APPLE_DOMAINS, true);
    }

    /** Whether the address is Apple's relay for the person's own («Hide My Email»). */
    public function relayed(): bool
    {
        return Str::afterLast($this->email, '@') === self::RELAY_DOMAIN;
    }

    /**
     * Apple's answer: the checked claims of the `id_token` (`sub`, `email`,
     * `email_verified`) and the answer's `user` field (JSON, the first time
     * only); null when it has no account id or address.
     *
     * @param  array<mixed>  $claims
     */
    public static function fromApple(array $claims, ?string $user): ?self
    {
        $id = $claims['sub'] ?? null;
        $email = $claims['email'] ?? null;

        if (! is_string($id) || $id === '' || ! is_string($email) || trim($email) === '') {
            return null;
        }

        return new self(
            id: $id,
            email: Str::lower(trim($email)),
            name: self::nameFrom($user),
            // A JSON boolean, or the string "true" in older tokens; anything else is not verified.
            emailVerified: in_array($claims['email_verified'] ?? null, [true, 'true'], true),
        );
    }

    /** «Ad Soyad» from `{"name": {"firstName": …, "lastName": …}}`; empty when there is none. */
    private static function nameFrom(?string $user): string
    {
        $data = $user === null ? null : json_decode($user, true);
        $name = is_array($data) ? ($data['name'] ?? null) : null;

        if (! is_array($name)) {
            return '';
        }

        $parts = [];

        foreach (['firstName', 'lastName'] as $key) {
            $part = $name[$key] ?? null;

            if (is_string($part) && trim($part) !== '') {
                $parts[] = trim($part);
            }
        }

        return mb_substr(implode(' ', $parts), 0, 255);
    }

    /** @return array{id: string, email: string, name: string, email_verified: bool} */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'email' => $this->email,
            'name' => $this->name,
            'email_verified' => $this->emailVerified,
        ];
    }

    /** @param  array<mixed>  $data */
    public static function fromArray(array $data): ?self
    {
        $id = $data['id'] ?? null;
        $email = $data['email'] ?? null;
        $name = $data['name'] ?? null;

        if (! is_string($id) || ! is_string($email) || ! is_string($name)) {
            return null;
        }

        return new self($id, $email, $name, ($data['email_verified'] ?? null) === true);
    }
}
