<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services\Sso;

use App\Modules\Identity\Exceptions\OidcException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * OIDC-Client gegen das Vereinsportal: Authorization Code + PKCE S256,
 * ID-Token-Validierung über JWKS. Nur für die Anmeldung (kein Refresh/kein
 * laufender Zugriff auf das Vereinsportal danach, siehe docs/VEREINSPORTAL_SSO.md).
 */
final class OidcClient
{
    public function __construct(
        private readonly OidcDiscoveryClient $discovery,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $redirectUri,
        private readonly string $scopes,
    ) {}

    public function authorizationUrl(string $state, string $nonce, string $codeChallenge): string
    {
        $endpoint = $this->discovery->discovery()['authorization_endpoint'];

        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $this->clientId,
            'redirect_uri' => $this->redirectUri,
            'scope' => $this->scopes,
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
        ]);

        return $endpoint.'?'.$query;
    }

    /**
     * Tauscht den Autorisierungscode gegen Tokens, validiert das ID-Token
     * gegen den erwarteten `nonce` und liefert dessen geprüfte Claims
     * zurück (u. a. `sub`, `email`, `name`, falls die Scopes gewährt wurden).
     *
     * @return array<string, mixed>
     */
    public function exchangeCode(string $code, string $codeVerifier, string $expectedNonce): array
    {
        $endpoint = $this->discovery->discovery()['token_endpoint'];

        try {
            $response = Http::asForm()->timeout(10)->post($endpoint, [
                'grant_type' => 'authorization_code',
                'client_id' => $this->clientId,
                'client_secret' => $this->clientSecret,
                'redirect_uri' => $this->redirectUri,
                'code' => $code,
                'code_verifier' => $codeVerifier,
            ]);
        } catch (Throwable $exception) {
            throw new OidcException('Vereinsportal-Token-Endpunkt nicht erreichbar.', previous: $exception);
        }

        if ($response->failed()) {
            throw new OidcException('Vereinsportal-Token-Endpunkt hat den Autorisierungscode abgelehnt.');
        }

        /** @var array{access_token?: string, id_token?: string} $body */
        $body = $response->json();

        if (! is_string($body['id_token'] ?? null) || $body['id_token'] === '') {
            throw new OidcException('Vereinsportal-Token-Antwort ohne id_token.');
        }

        return $this->validateIdToken($body['id_token'], $expectedNonce);
    }

    /**
     * Prüft Signatur (RS256 über JWKS), Issuer, Audience, Ablauf und
     * `nonce` eines ID-Tokens. Wirft bei jedem Fehler fail-closed eine
     * OidcException; `firebase/php-jwt` prüft dabei bereits `exp`/`iat`/`nbf`.
     *
     * @return array<string, mixed>
     */
    private function validateIdToken(string $idToken, string $expectedNonce): array
    {
        $discovery = $this->discovery->discovery();
        $jwks = $this->discovery->jwks();

        try {
            $keys = JWK::parseKeySet($jwks);
            $decoded = JWT::decode($idToken, $keys);
        } catch (Throwable $exception) {
            throw new OidcException('Vereinsportal-ID-Token-Signatur ungültig: '.$exception->getMessage(), previous: $exception);
        }

        /** @var array<string, mixed> $claims */
        $claims = (array) json_decode((string) json_encode($decoded), associative: true);

        if (($claims['iss'] ?? null) !== $discovery['issuer']) {
            throw new OidcException('Vereinsportal-ID-Token: unerwarteter Issuer.');
        }

        $audience = $claims['aud'] ?? null;
        $audienceOk = $audience === $this->clientId
            || (is_array($audience) && in_array($this->clientId, $audience, true));

        if (! $audienceOk) {
            throw new OidcException('Vereinsportal-ID-Token: unerwartete Audience.');
        }

        if (! is_string($claims['nonce'] ?? null) || ! hash_equals($claims['nonce'], $expectedNonce)) {
            throw new OidcException('Vereinsportal-ID-Token: nonce stimmt nicht mit dem Anmeldevorgang überein.');
        }

        if (! is_string($claims['sub'] ?? null) || $claims['sub'] === '') {
            throw new OidcException('Vereinsportal-ID-Token ohne sub-Claim.');
        }

        return $claims;
    }
}
