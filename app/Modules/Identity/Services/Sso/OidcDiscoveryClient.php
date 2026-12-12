<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services\Sso;

use App\Modules\Identity\Exceptions\OidcException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/** OIDC-Discovery-Dokument und Schlüsselliste (JWKS) des Vereinsportals, kurz zwischengespeichert. */
final class OidcDiscoveryClient
{
    private const CACHE_TTL_SECONDS = 300;

    public function __construct(private readonly string $baseUrl) {}

    /** @return array<string, mixed> */
    public function discovery(): array
    {
        return Cache::remember(
            'vereinsportal:oidc:discovery:'.md5($this->baseUrl),
            self::CACHE_TTL_SECONDS,
            function (): array {
                $url = rtrim($this->baseUrl, '/').'/.well-known/openid-configuration';

                try {
                    $response = Http::timeout(10)->get($url);
                } catch (Throwable $exception) {
                    Log::warning('Vereinsportal-Discovery: Verbindungsfehler.', [
                        'url' => $url,
                        'exception' => $exception::class,
                        'message' => $exception->getMessage(),
                    ]);

                    throw new OidcException('Vereinsportal-Discovery-Dokument nicht erreichbar oder fehlerhaft.', previous: $exception);
                }

                if ($response->failed()) {
                    Log::warning('Vereinsportal-Discovery: fehlerhafte HTTP-Antwort.', [
                        'url' => $url,
                        'status' => $response->status(),
                        'headers' => $response->headers(),
                        'body' => mb_substr($response->body(), 0, 2000),
                    ]);

                    throw new OidcException('Vereinsportal-Discovery-Dokument nicht erreichbar oder fehlerhaft.');
                }

                /** @var array<string, mixed> $body */
                $body = $response->json();

                foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri', 'issuer'] as $required) {
                    if (! is_string($body[$required] ?? null) || $body[$required] === '') {
                        throw new OidcException("Vereinsportal-Discovery-Dokument ohne gültiges Feld \"{$required}\".");
                    }
                }

                return $body;
            }
        );
    }

    /** @return array<string, mixed> */
    public function jwks(): array
    {
        return Cache::remember(
            'vereinsportal:oidc:jwks:'.md5($this->baseUrl),
            self::CACHE_TTL_SECONDS,
            function (): array {
                $url = $this->discovery()['jwks_uri'];

                try {
                    $response = Http::timeout(10)->get($url);
                } catch (Throwable $exception) {
                    throw new OidcException('Vereinsportal-Schlüsselliste (JWKS) nicht erreichbar.', previous: $exception);
                }

                if ($response->failed()) {
                    throw new OidcException("Vereinsportal-Schlüsselliste (JWKS) antwortete mit Status {$response->status()}.");
                }

                /** @var array<string, mixed> $body */
                $body = $response->json();

                return $body;
            }
        );
    }
}
