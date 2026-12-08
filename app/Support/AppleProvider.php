<?php

namespace App\Support;

use DomainException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User;
use UnexpectedValueException;

/**
 * Sign in with Apple's web flow on Socialite (ADR 040 decisions 1, 3–6), with
 * `firebase/php-jwt`, which Socialite already requires. Socialite keeps the
 * `state` in the session and checks it; this class adds what Apple does
 * otherwise: the answer posted to the Return URL (`response_mode=form_post`),
 * a client secret signed with the operator's key per token request, and the
 * person read from the `id_token`, whose signature, issuer, audience and
 * expiry are checked against Apple's published keys.
 */
final class AppleProvider extends AbstractProvider
{
    public const string ISSUER = 'https://appleid.apple.com';

    /** How long a client secret lives: one token request (decision 3). */
    public const int SECRET_SECONDS = 300;

    /** How far Apple's clock and ours may differ when the `id_token` is read. */
    public const int LEEWAY_SECONDS = 60;

    /** @var list<string> */
    protected $scopes = ['name', 'email'];

    protected $scopeSeparator = ' ';

    protected $encodingType = PHP_QUERY_RFC3986;

    /**
     * @param  array<string, mixed>  $guzzle
     */
    public function __construct(
        Request $request,
        string $clientId,
        private readonly string $teamId,
        private readonly string $keyId,
        #[\SensitiveParameter] private readonly string $privateKey,
        string $redirectUrl,
        array $guzzle = [],
    ) {
        parent::__construct($request, $clientId, '', $redirectUrl, $guzzle);
    }

    protected function getAuthUrl($state): string
    {
        return $this->buildAuthUrlFromBase(self::ISSUER.'/auth/authorize', $state);
    }

    /**
     * Asking for the name or the address obliges Apple to post its answer.
     *
     * @return array<string, mixed>
     */
    protected function getCodeFields($state = null): array
    {
        return [...parent::getCodeFields($state), 'response_mode' => 'form_post'];
    }

    protected function getTokenUrl(): string
    {
        return self::ISSUER.'/auth/token';
    }

    /** The code Apple's answer carries; empty when it carries none, which Apple refuses. */
    protected function getCode(): string
    {
        $code = $this->request->input('code');

        return is_string($code) ? $code : '';
    }

    /** @return array<string, string> */
    protected function getTokenFields($code): array
    {
        return [
            'grant_type' => 'authorization_code',
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret(),
            'code' => $code,
            'redirect_uri' => $this->redirectUrl,
        ];
    }

    /**
     * Apple's client secret: an ES256 JWT from the operator's key, for this
     * one token request (decision 3). Its times are the real clock's, which
     * Apple checks.
     *
     * @throws DomainException when the configured key is not a private key
     */
    public function clientSecret(): string
    {
        $key = openssl_pkey_get_private(self::pem($this->privateKey));

        if ($key === false) {
            throw new DomainException('The Apple key is not a private key.');
        }

        $now = time();

        return JWT::encode([
            'iss' => $this->teamId,
            'iat' => $now,
            'exp' => $now + self::SECRET_SECONDS,
            'aud' => self::ISSUER,
            'sub' => $this->clientId,
        ], $key, 'ES256', $this->keyId);
    }

    /**
     * The `.p8` key as PEM, given whole (with real or `\n` line ends) or as
     * its base64 body on one line, as `.env` holds it more easily.
     */
    public static function pem(#[\SensitiveParameter] string $key): string
    {
        $body = (string) preg_replace('/-----[A-Z ]+-----|\\\\n|\s+/', '', $key);

        return "-----BEGIN PRIVATE KEY-----\n".chunk_split($body, 64, "\n")."-----END PRIVATE KEY-----\n";
    }

    /**
     * The person Apple answered for: Socialite's `state` check, the code
     * exchanged for tokens, and the `id_token`'s checked claims as the
     * user's raw data. Apple has no userinfo endpoint.
     *
     * @throws InvalidStateException when the `state` is not this session's
     * @throws UnexpectedValueException when the `id_token` is missing or does not check
     */
    public function user(): User
    {
        if ($this->user instanceof User) {
            return $this->user;
        }

        if ($this->hasInvalidState()) {
            throw new InvalidStateException;
        }

        $response = $this->getAccessTokenResponse($this->getCode());
        $idToken = is_array($response) ? ($response['id_token'] ?? null) : null;

        if (! is_string($idToken) || $idToken === '') {
            throw new UnexpectedValueException('Apple answered without an id_token.');
        }

        return $this->user = $this->mapUserToObject($this->getUserByToken($idToken));
    }

    /**
     * The `id_token`'s claims once its signature (Apple's published keys),
     * issuer, audience and expiry check (decision 6).
     *
     * @param  string  $token  the `id_token`
     * @return array<string, mixed>
     *
     * @throws UnexpectedValueException
     */
    protected function getUserByToken($token): array
    {
        $keys = json_decode((string) $this->getHttpClient()->get(self::ISSUER.'/auth/keys')->getBody(), true);

        if (! is_array($keys) || ! is_array($keys['keys'] ?? null)) {
            throw new UnexpectedValueException('Apple answered without its keys.');
        }

        $leeway = JWT::$leeway;
        JWT::$leeway = self::LEEWAY_SECONDS;

        try {
            $claims = (array) JWT::decode($token, JWK::parseKeySet($keys, 'RS256'));
        } catch (DomainException|InvalidArgumentException $exception) {
            throw new UnexpectedValueException('Apple\'s id_token could not be read.', previous: $exception);
        } finally {
            JWT::$leeway = $leeway;
        }

        if (($claims['iss'] ?? null) !== self::ISSUER || ($claims['aud'] ?? null) !== $this->clientId) {
            throw new UnexpectedValueException('Apple\'s id_token is not for this client.');
        }

        return $claims;
    }

    /** @param  array<string, mixed>  $user */
    protected function mapUserToObject(array $user): User
    {
        return (new User)->setRaw($user)->map([
            'id' => $user['sub'] ?? null,
            'email' => $user['email'] ?? null,
        ]);
    }
}
