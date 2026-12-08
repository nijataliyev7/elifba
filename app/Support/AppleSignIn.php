<?php

namespace App\Support;

use App\Enums\SignInProvider;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use JsonException;

/**
 * Sign in with Apple (docs/architecture.md §7 "Apple sign-in", ADR 040):
 * whether it is on, the Apple client, the session keys of a round trip, and
 * the answer's hop — Apple posts its answer cross-site, without the `lax`
 * session cookie, so the answer waits in the cache, encrypted, for the GET
 * that carries the session (decision 5). What it shares with Google
 * sign-in is `SignIn`.
 */
final class AppleSignIn
{
    /** What the round trip to Apple is for, as `google.intent` is for Google. */
    public const string INTENT = 'apple.intent';

    /** A new account's Apple profile and «Məni xatırla» choice, kept until the completion page. */
    public const string PENDING = 'apple.pending';

    /** The fields of Apple's answer the hop keeps; nothing else is read from it. */
    public const array ANSWER_FIELDS = ['code', 'state', 'error', 'user'];

    /** The longest field the hop keeps (the `user` JSON with a name and an address). */
    public const int ANSWER_FIELD_BYTES = 4096;

    public const int ANSWER_MINUTES = 5;

    private const string ANSWER_CACHE = 'apple.answer.';

    /** On only when the operator set the Services ID, the team, the key's id and the key. */
    public static function enabled(): bool
    {
        return filled(Config::get('services.apple.client_id'))
            && filled(Config::get('services.apple.team_id'))
            && filled(Config::get('services.apple.key_id'))
            && filled(Config::get('services.apple.private_key'));
    }

    /**
     * Apple's client for this request. The Return URL is the configured path
     * on the host the person used; built per request, as Google's is.
     */
    public static function provider(Request $request): AppleProvider
    {
        return new AppleProvider(
            $request,
            Config::string('services.apple.client_id'),
            Config::string('services.apple.team_id'),
            Config::string('services.apple.key_id'),
            Config::string('services.apple.private_key'),
            url(Config::string('services.apple.redirect')),
            Config::array('services.apple.guzzle', []),
        );
    }

    /** Whether the account confirms who it is with Apple (`SignInProvider::canConfirm()`). */
    public static function canConfirm(User $user): bool
    {
        return SignInProvider::Apple->canConfirm($user);
    }

    /**
     * Keeps the answer Apple posted — its string fields, none longer than
     * `ANSWER_FIELD_BYTES` — encrypted for `ANSWER_MINUTES`, and gives the
     * random key the GET fetches it by. The key holds nothing of a person.
     */
    public static function keepAnswer(Request $request): string
    {
        $answer = [];

        foreach (self::ANSWER_FIELDS as $field) {
            $value = $request->post($field);

            if (is_string($value) && strlen($value) <= self::ANSWER_FIELD_BYTES) {
                $answer[$field] = $value;
            }
        }

        $key = Str::random(40);

        Cache::put(
            self::ANSWER_CACHE.$key,
            Crypt::encryptString((string) json_encode($answer)),
            now()->addMinutes(self::ANSWER_MINUTES),
        );

        return $key;
    }

    /**
     * The answer kept under $key, once: null when there is none, it expired
     * or it was already taken.
     *
     * @return array<string, string>|null
     */
    public static function pullAnswer(mixed $key): ?array
    {
        if (! is_string($key) || strlen($key) !== 40 || ! ctype_alnum($key)) {
            return null;
        }

        $kept = Cache::pull(self::ANSWER_CACHE.$key);

        if (! is_string($kept)) {
            return null;
        }

        try {
            $answer = json_decode(Crypt::decryptString($kept), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            return null;
        }

        if (! is_array($answer)) {
            return null;
        }

        $fields = [];

        foreach (self::ANSWER_FIELDS as $field) {
            $value = $answer[$field] ?? null;

            if (is_string($value)) {
                $fields[$field] = $value;
            }
        }

        return $fields;
    }
}
