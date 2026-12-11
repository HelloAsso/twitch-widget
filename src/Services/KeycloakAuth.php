<?php

namespace App\Services;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Throwable;

use function OAuth\PKCE\generatePair;

/**
 * « Se connecter avec HelloAsso » : flux OpenID Connect (code d'autorisation + PKCE) vers le realm
 * Keycloak de HelloAsso.
 *
 * Keycloak ne sert qu'à identifier l'utilisateur : on lit l'ID token une seule fois (sub, email) pour ouvrir
 * la session locale, aucun token n'est conservé. Le service ne touche pas à la session PHP : l'appelant
 * garde dans la session ce que renvoie createAuthorizationRequest() entre la redirection et le retour.
 */
class KeycloakAuth
{
    private ?array $discovery = null;

    /**
     * @param string $issuerUrl URL du realm, ex. https://connect.helloasso.com/realms/helloasso
     */
    public function __construct(
        private ClientInterface $http,
        private string $issuerUrl,
        private string $clientId,
        private string $clientSecret,
        private string $redirectUri,
        private bool $enabled,
    ) {
        $this->issuerUrl = rtrim($issuerUrl, '/');
    }

    /**
     * Le bouton n'apparaît que si la fonctionnalité est activée et entièrement configurée.
     */
    public function isEnabled(): bool
    {
        return $this->enabled
            && $this->issuerUrl !== ''
            && $this->clientId !== ''
            && $this->clientSecret !== '';
    }

    /**
     * Prépare la redirection vers Keycloak.
     *
     * @return array{url: string, state: string, nonce: string, code_verifier: string}
     * @throws KeycloakAuthException
     */
    public function createAuthorizationRequest(): array
    {
        $endpoint = $this->discoveryValue('authorization_endpoint');
        $pair = generatePair();
        $state = bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(16));

        $url = $endpoint . (str_contains($endpoint, '?') ? '&' : '?') . http_build_query([
            'client_id' => $this->clientId,
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'redirect_uri' => $this->redirectUri,
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => $pair->getChallenge(),
            'code_challenge_method' => 'S256',
        ]);

        return [
            'url' => $url,
            'state' => $state,
            'nonce' => $nonce,
            'code_verifier' => $pair->getVerifier(),
        ];
    }

    /**
     * Échange le code d'autorisation puis vérifie l'ID token (signature, émetteur, audience, expiration, nonce).
     *
     * @return array<string, mixed> Les claims de l'ID token (sub, email, ...)
     * @throws KeycloakAuthException
     */
    public function fetchClaims(string $code, string $codeVerifier, string $expectedNonce): array
    {
        if ($expectedNonce === '') {
            throw new KeycloakAuthException('Nonce attendu manquant.');
        }

        try {
            $response = $this->http->request('POST', $this->discoveryValue('token_endpoint'), [
                'auth' => [$this->clientId, $this->clientSecret],
                'form_params' => [
                    'grant_type' => 'authorization_code',
                    'code' => $code,
                    'redirect_uri' => $this->redirectUri,
                    'code_verifier' => $codeVerifier,
                ],
                'headers' => ['Accept' => 'application/json'],
            ]);
        } catch (GuzzleException $e) {
            throw new KeycloakAuthException('Échange du code d\'autorisation refusé par Keycloak.', 0, $e);
        }

        $token = json_decode((string) $response->getBody(), true);
        $idToken = is_array($token) ? ($token['id_token'] ?? null) : null;
        if (!is_string($idToken) || $idToken === '') {
            throw new KeycloakAuthException('Réponse du endpoint token sans id_token.');
        }

        $claims = $this->decodeIdToken($idToken);

        if (!hash_equals($this->issuerUrl, rtrim((string) ($claims['iss'] ?? ''), '/'))) {
            throw new KeycloakAuthException('Émetteur (iss) de l\'ID token inattendu.');
        }

        $audience = (array) ($claims['aud'] ?? []);
        if (!in_array($this->clientId, $audience, true)) {
            throw new KeycloakAuthException('Audience (aud) de l\'ID token inattendue.');
        }
        if (count($audience) > 1 && ($claims['azp'] ?? null) !== $this->clientId) {
            throw new KeycloakAuthException('Partie autorisée (azp) de l\'ID token inattendue.');
        }

        if (!hash_equals($expectedNonce, (string) ($claims['nonce'] ?? ''))) {
            throw new KeycloakAuthException('Nonce de l\'ID token inattendu.');
        }

        if (!is_string($claims['sub'] ?? null) || $claims['sub'] === '') {
            throw new KeycloakAuthException('ID token sans sub.');
        }

        return $claims;
    }

    /**
     * Vérifie la signature avec les clés publiées par Keycloak (RS256 uniquement) et l'expiration.
     */
    private function decodeIdToken(string $idToken): array
    {
        $previousLeeway = JWT::$leeway;
        JWT::$leeway = 30;

        try {
            $keys = JWK::parseKeySet($this->fetchJson($this->discoveryValue('jwks_uri')), 'RS256');
            return (array) JWT::decode($idToken, $keys);
        } catch (KeycloakAuthException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new KeycloakAuthException('ID token invalide : ' . $e->getMessage(), 0, $e);
        } finally {
            JWT::$leeway = $previousLeeway;
        }
    }

    private function discoveryValue(string $key): string
    {
        $this->discovery ??= $this->fetchJson($this->issuerUrl . '/.well-known/openid-configuration');

        $value = $this->discovery[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw new KeycloakAuthException("Document de découverte OIDC sans $key.");
        }

        return $value;
    }

    private function fetchJson(string $url): array
    {
        try {
            $response = $this->http->request('GET', $url, ['headers' => ['Accept' => 'application/json']]);
        } catch (GuzzleException $e) {
            throw new KeycloakAuthException('Keycloak injoignable.', 0, $e);
        }

        $data = json_decode((string) $response->getBody(), true);
        if (!is_array($data)) {
            throw new KeycloakAuthException('Réponse JSON invalide de Keycloak.');
        }

        return $data;
    }
}
