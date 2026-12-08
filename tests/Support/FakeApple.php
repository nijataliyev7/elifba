<?php

namespace Tests\Support;

use Firebase\JWT\JWT;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use OpenSSLAsymmetricKey;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/**
 * Tests never reach Apple (ADR 040). This configures a Sign in with Apple
 * client — a Services ID and an EC key of its own, as the operator's `.p8`
 * — whose HTTP client answers Apple's token and keys endpoints itself: the
 * `id_token` is signed with an RSA key whose public half `/auth/keys`
 * publishes, so the provider's own checks of the state, the signature, the
 * issuer, the audience and the expiry still run. It records every request.
 */
final class FakeApple
{
    public const string CLIENT_ID = 'io.elifba.test';

    public const string TEAM_ID = 'TEAM123456';

    public const string KEY_ID = 'KEY1234567';

    public const string APPLE_KID = 'apple-test-kid';

    /** The operator's key and Apple's, made once a process: making RSA keys is slow. */
    private static ?OpenSSLAsymmetricKey $operatorKey = null;

    private static ?OpenSSLAsymmetricKey $appleKey = null;

    /**
     * The claims of the `id_token` Apple answers with; `iss`, `aud`, `iat`
     * and `exp` are added when it is signed unless set here.
     *
     * @var array<string, mixed>
     */
    public array $claims = [
        'sub' => '001234.0a1b2c3d4e5f60718293a4b5c6d7e8f9.1234',
        'email' => 'aygun@icloud.com',
        'email_verified' => true,
        'is_private_email' => false,
        'auth_time' => 1,
        'nonce_supported' => true,
    ];

    /** @var list<RequestInterface> */
    public array $requests = [];

    /** Apple refuses the code (an expired or replayed one). */
    public bool $rejectsCode = false;

    /** Apple cannot be reached. */
    public bool $down = false;

    /** The `id_token` is signed with a key Apple never published. */
    public bool $forged = false;

    /** The token endpoint answers without an `id_token`. */
    public bool $withoutIdToken = false;

    public static function install(): self
    {
        $fake = new self;

        config([
            'services.apple.client_id' => self::CLIENT_ID,
            'services.apple.team_id' => self::TEAM_ID,
            'services.apple.key_id' => self::KEY_ID,
            'services.apple.private_key' => self::operatorPem(),
            'services.apple.guzzle' => [
                'handler' => HandlerStack::create(fn (RequestInterface $request): PromiseInterface => $fake->answer($request)),
            ],
        ]);

        return $fake;
    }

    /** @param  array<string, mixed>  $claims */
    public function answers(array $claims): self
    {
        $this->claims = [...$this->claims, ...$claims];

        return $this;
    }

    /** The operator's `.p8` key, as PEM. */
    public static function operatorPem(): string
    {
        openssl_pkey_export(self::operatorKey(), $pem);

        return (string) $pem;
    }

    /** The public half of the operator's key, to check the client secret with. */
    public static function operatorPublicPem(): string
    {
        $details = openssl_pkey_get_details(self::operatorKey());

        return is_array($details) && is_string($details['key'] ?? null) ? $details['key'] : '';
    }

    /**
     * The form fields of the token request (code, client secret, redirect URI).
     *
     * @return array<mixed>
     */
    public function tokenRequest(): array
    {
        foreach ($this->requests as $request) {
            if ((string) $request->getUri() === 'https://appleid.apple.com/auth/token') {
                parse_str((string) $request->getBody(), $fields);

                return $fields;
            }
        }

        throw new RuntimeException('No token request was made.');
    }

    private function answer(RequestInterface $request): PromiseInterface
    {
        $this->requests[] = $request;
        $url = (string) $request->getUri();

        if ($this->down) {
            return Create::rejectionFor(new ConnectException('Apple is down', $request));
        }

        if ($url === 'https://appleid.apple.com/auth/token') {
            return Create::promiseFor(match (true) {
                $this->rejectsCode => $this->json(400, ['error' => 'invalid_grant']),
                $this->withoutIdToken => $this->json(200, ['access_token' => 'a.test', 'token_type' => 'Bearer', 'expires_in' => 3600]),
                default => $this->json(200, [
                    'access_token' => 'a.test-access-token',
                    'token_type' => 'Bearer',
                    'expires_in' => 3600,
                    'refresh_token' => 'r.test-refresh-token',
                    'id_token' => $this->idToken(),
                ]),
            });
        }

        if ($url === 'https://appleid.apple.com/auth/keys') {
            return Create::promiseFor($this->json(200, ['keys' => [self::jwk(self::appleKey(), self::APPLE_KID)]]));
        }

        throw new RuntimeException("Unexpected request to {$url}");
    }

    private function idToken(): string
    {
        $now = time();
        $key = $this->forged ? self::newRsaKey() : self::appleKey();

        return JWT::encode([
            'iss' => 'https://appleid.apple.com',
            'aud' => self::CLIENT_ID,
            'iat' => $now,
            'exp' => $now + 600,
            ...$this->claims,
        ], $key, 'RS256', self::APPLE_KID);
    }

    /** @return array<string, string> */
    private static function jwk(OpenSSLAsymmetricKey $key, string $kid): array
    {
        $details = openssl_pkey_get_details($key);
        $rsa = is_array($details) && is_array($details['rsa'] ?? null) ? $details['rsa'] : [];

        return [
            'kty' => 'RSA',
            'kid' => $kid,
            'use' => 'sig',
            'alg' => 'RS256',
            'n' => JWT::urlsafeB64Encode((string) ($rsa['n'] ?? '')),
            'e' => JWT::urlsafeB64Encode((string) ($rsa['e'] ?? '')),
        ];
    }

    private static function operatorKey(): OpenSSLAsymmetricKey
    {
        return self::$operatorKey ??= self::made(openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]));
    }

    private static function appleKey(): OpenSSLAsymmetricKey
    {
        return self::$appleKey ??= self::newRsaKey();
    }

    private static function newRsaKey(): OpenSSLAsymmetricKey
    {
        return self::made(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]));
    }

    private static function made(OpenSSLAsymmetricKey|false $key): OpenSSLAsymmetricKey
    {
        return $key !== false ? $key : throw new RuntimeException('OpenSSL could not make a key.');
    }

    /** @param  array<string, mixed>  $body */
    private function json(int $status, array $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}
