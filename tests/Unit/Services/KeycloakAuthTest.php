<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\KeycloakAuth;
use App\Services\KeycloakAuthException;
use Firebase\JWT\JWT;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * Flux OpenID Connect vers Keycloak : URL d'autorisation, échange du code et vérification de l'ID token.
 * Keycloak est simulé (MockHandler) avec une vraie paire de clés RSA, pour vérifier la signature pour de bon.
 */
class KeycloakAuthTest extends TestCase
{
    private const ISSUER = 'https://connect.example.test/realms/helloasso';
    private const CLIENT_ID = 'stream';
    private const REDIRECT_URI = 'https://stream.example.test/auth/keycloak/callback';
    private const KID = 'test-key';

    private \OpenSSLAsymmetricKey $privateKey;
    private array $jwks;
    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    private array $history = [];

    protected function setUp(): void
    {
        [$this->privateKey, $this->jwks] = $this->generateKeyPair(self::KID);
        $this->history = [];
    }

    // =====================================================================
    // isEnabled()
    // =====================================================================

    public function testDisabledWhenFlagIsOff(): void
    {
        $this->assertFalse($this->auth([], enabled: false)->isEnabled());
    }

    public function testDisabledWhenSecretIsMissing(): void
    {
        $this->assertFalse($this->auth([], secret: '')->isEnabled());
    }

    public function testDisabledWhenIssuerIsMissing(): void
    {
        $this->assertFalse($this->auth([], issuer: '')->isEnabled());
    }

    public function testEnabledWhenFullyConfigured(): void
    {
        $this->assertTrue($this->auth([])->isEnabled());
    }

    // =====================================================================
    // createAuthorizationRequest()
    // =====================================================================

    public function testAuthorizationRequestCarriesPkceStateAndNonce(): void
    {
        $request = $this->auth([$this->discoveryResponse()])->createAuthorizationRequest();

        $this->assertStringStartsWith(self::ISSUER . '/protocol/openid-connect/auth?', $request['url']);
        parse_str((string) parse_url($request['url'], PHP_URL_QUERY), $query);

        $this->assertSame(self::CLIENT_ID, $query['client_id']);
        $this->assertSame('code', $query['response_type']);
        $this->assertSame('openid email profile', $query['scope']);
        $this->assertSame(self::REDIRECT_URI, $query['redirect_uri']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame($request['state'], $query['state']);
        $this->assertSame($request['nonce'], $query['nonce']);
        $this->assertNotSame($request['state'], $request['nonce']);

        $expectedChallenge = rtrim(strtr(base64_encode(hash('sha256', $request['code_verifier'], true)), '+/', '-_'), '=');
        $this->assertSame($expectedChallenge, $query['code_challenge']);
    }

    public function testAuthorizationRequestsAreDifferentEachTime(): void
    {
        $auth = $this->auth([$this->discoveryResponse()]);

        $first = $auth->createAuthorizationRequest();
        $second = $auth->createAuthorizationRequest();

        $this->assertNotSame($first['state'], $second['state']);
        $this->assertNotSame($first['code_verifier'], $second['code_verifier']);
    }

    public function testAuthorizationRequestFailsWhenKeycloakIsUnreachable(): void
    {
        $auth = $this->auth([new ConnectException('down', new Request('GET', 'https://connect.example.test'))]);

        $this->expectException(KeycloakAuthException::class);
        $auth->createAuthorizationRequest();
    }

    // =====================================================================
    // fetchClaims()
    // =====================================================================

    public function testFetchClaimsReturnsVerifiedClaims(): void
    {
        $idToken = $this->idToken(['email' => 'zoe@example.org']);
        $auth = $this->auth($this->tokenFlow($idToken));

        $claims = $auth->fetchClaims('the-code', 'the-verifier', 'the-nonce');

        $this->assertSame('f:abc:42', $claims['sub']);
        $this->assertSame('zoe@example.org', $claims['email']);
    }

    public function testFetchClaimsSendsCodeVerifierAndClientCredentials(): void
    {
        $auth = $this->auth($this->tokenFlow($this->idToken()));

        $auth->fetchClaims('the-code', 'the-verifier', 'the-nonce');

        $tokenRequest = $this->history[1]['request'];
        $this->assertSame('POST', $tokenRequest->getMethod());
        $this->assertSame(self::ISSUER . '/protocol/openid-connect/token', (string) $tokenRequest->getUri());
        $this->assertSame('Basic ' . base64_encode(self::CLIENT_ID . ':the-secret'), $tokenRequest->getHeaderLine('Authorization'));

        parse_str((string) $tokenRequest->getBody(), $form);
        $this->assertSame('authorization_code', $form['grant_type']);
        $this->assertSame('the-code', $form['code']);
        $this->assertSame('the-verifier', $form['code_verifier']);
        $this->assertSame(self::REDIRECT_URI, $form['redirect_uri']);
    }

    public function testFetchClaimsAcceptsAudienceListWithMatchingAuthorizedParty(): void
    {
        $idToken = $this->idToken(['aud' => [self::CLIENT_ID, 'account'], 'azp' => self::CLIENT_ID]);

        $claims = $this->auth($this->tokenFlow($idToken))->fetchClaims('c', 'v', 'the-nonce');

        $this->assertSame('f:abc:42', $claims['sub']);
    }

    public function testFetchClaimsRejectsWrongNonce(): void
    {
        $this->assertRejected($this->idToken(['nonce' => 'another-nonce']));
    }

    public function testFetchClaimsRejectsWrongIssuer(): void
    {
        $this->assertRejected($this->idToken(['iss' => 'https://evil.example.test/realms/helloasso']));
    }

    public function testFetchClaimsRejectsWrongAudience(): void
    {
        $this->assertRejected($this->idToken(['aud' => 'another-client']));
    }

    public function testFetchClaimsRejectsAudienceListWithoutMatchingAuthorizedParty(): void
    {
        $this->assertRejected($this->idToken(['aud' => [self::CLIENT_ID, 'account'], 'azp' => 'account']));
    }

    public function testFetchClaimsRejectsExpiredToken(): void
    {
        $this->assertRejected($this->idToken(['exp' => time() - 3600, 'iat' => time() - 7200]));
    }

    public function testFetchClaimsRejectsTokenWithoutSub(): void
    {
        $this->assertRejected($this->idToken(['sub' => '']));
    }

    public function testFetchClaimsRejectsTokenSignedWithAnotherKey(): void
    {
        [$otherKey] = $this->generateKeyPair(self::KID);

        $this->assertRejected($this->idToken([], $otherKey));
    }

    public function testFetchClaimsRejectsKeyConfusionAttack(): void
    {
        // Jeton HS256 signé avec la clé publique du serveur comme secret : doit être refusé, seul RS256 est accepté.
        $publicKeyPem = openssl_pkey_get_details($this->privateKey)['key'];
        $forged = JWT::encode($this->claims(), $publicKeyPem, 'HS256', self::KID);

        $this->assertRejected($forged);
    }

    public function testFetchClaimsRejectsMissingIdToken(): void
    {
        $auth = $this->auth([
            $this->discoveryResponse(),
            new Response(200, [], json_encode(['access_token' => 'x'])),
        ]);

        $this->expectException(KeycloakAuthException::class);
        $auth->fetchClaims('c', 'v', 'the-nonce');
    }

    public function testFetchClaimsFailsWhenTokenEndpointRefusesTheCode(): void
    {
        $auth = $this->auth([
            $this->discoveryResponse(),
            new Response(400, [], json_encode(['error' => 'invalid_grant'])),
        ]);

        $this->expectException(KeycloakAuthException::class);
        $auth->fetchClaims('c', 'v', 'the-nonce');
    }

    public function testFetchClaimsRequiresAnExpectedNonce(): void
    {
        $this->expectException(KeycloakAuthException::class);
        $this->auth([])->fetchClaims('c', 'v', '');
    }

    // =====================================================================
    // Helpers
    // =====================================================================

    private function assertRejected(string $idToken): void
    {
        $auth = $this->auth($this->tokenFlow($idToken));

        $this->expectException(KeycloakAuthException::class);
        $auth->fetchClaims('c', 'v', 'the-nonce');
    }

    /**
     * @param array<int, mixed> $responses Réponses (ou exceptions) dans l'ordre des appels HTTP attendus
     */
    private function auth(
        array $responses,
        bool $enabled = true,
        string $secret = 'the-secret',
        string $issuer = self::ISSUER,
    ): KeycloakAuth {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new KeycloakAuth(
            new Client(['handler' => $stack]),
            $issuer,
            self::CLIENT_ID,
            $secret,
            self::REDIRECT_URI,
            $enabled,
        );
    }

    /**
     * Les trois appels de fetchClaims() : découverte, échange du code, clés publiques.
     */
    private function tokenFlow(string $idToken): array
    {
        return [
            $this->discoveryResponse(),
            new Response(200, [], json_encode(['access_token' => 'unused', 'id_token' => $idToken])),
            new Response(200, [], json_encode($this->jwks)),
        ];
    }

    private function discoveryResponse(): Response
    {
        return new Response(200, [], json_encode([
            'issuer' => self::ISSUER,
            'authorization_endpoint' => self::ISSUER . '/protocol/openid-connect/auth',
            'token_endpoint' => self::ISSUER . '/protocol/openid-connect/token',
            'jwks_uri' => self::ISSUER . '/protocol/openid-connect/certs',
        ]));
    }

    private function claims(array $overrides = []): array
    {
        return array_merge([
            'iss' => self::ISSUER,
            'aud' => self::CLIENT_ID,
            'sub' => 'f:abc:42',
            'nonce' => 'the-nonce',
            'email' => 'zoe@example.org',
            'iat' => time(),
            'exp' => time() + 300,
        ], $overrides);
    }

    private function idToken(array $overrides = [], ?\OpenSSLAsymmetricKey $signingKey = null): string
    {
        $pem = '';
        openssl_pkey_export($signingKey ?? $this->privateKey, $pem);

        return JWT::encode($this->claims($overrides), $pem, 'RS256', self::KID);
    }

    /**
     * @return array{0: \OpenSSLAsymmetricKey, 1: array{keys: list<array<string, string>>}}
     */
    private function generateKeyPair(string $kid): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $rsa = openssl_pkey_get_details($key)['rsa'];
        $base64Url = static fn(string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

        return [$key, ['keys' => [[
            'kty' => 'RSA',
            'use' => 'sig',
            'alg' => 'RS256',
            'kid' => $kid,
            'n' => $base64Url($rsa['n']),
            'e' => $base64Url($rsa['e']),
        ]]]];
    }
}
