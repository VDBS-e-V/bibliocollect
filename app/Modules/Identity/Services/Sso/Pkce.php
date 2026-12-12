<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services\Sso;

use Illuminate\Support\Str;

/**
 * PKCE S256 nach RFC 7636 sowie zufällige `state`/`nonce`-Werte für den
 * OIDC-Autorisierungscode-Fluss gegen das Vereinsportal.
 */
final class Pkce
{
    /** Kryptographisch zufälliger Code-Verifier, 43–128 Zeichen laut RFC 7636 (hier 64 Bytes -> 86 Zeichen Base64url). */
    public static function generateCodeVerifier(): string
    {
        return self::base64UrlEncode(random_bytes(64));
    }

    /** S256-Challenge zu einem Code-Verifier (SHA-256, Base64url ohne Padding). */
    public static function codeChallengeFor(string $codeVerifier): string
    {
        return self::base64UrlEncode(hash('sha256', $codeVerifier, binary: true));
    }

    /** Zufälliger `state`-Wert gegen CSRF im Callback. */
    public static function generateState(): string
    {
        return (string) Str::random(40);
    }

    /** Zufälliger `nonce`-Wert gegen Replay/ID-Token-Einschleusung. */
    public static function generateNonce(): string
    {
        return (string) Str::random(40);
    }

    private static function base64UrlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
