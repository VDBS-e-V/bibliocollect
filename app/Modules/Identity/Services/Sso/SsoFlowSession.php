<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services\Sso;

use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;

/**
 * Serverseitige Session-Ablage für den laufenden OIDC-Anmeldevorgang gegen
 * das Vereinsportal. Der Browser erhält nur das Laravel-Session-Cookie,
 * nie `state`/`nonce`/`code_verifier` direkt.
 *
 * Ein zweiter, in einem weiteren Tab gestarteter Anmeldevorgang überschreibt
 * bewusst den Eintrag des ersten, noch nicht abgeschlossenen Versuchs;
 * dessen Rückruf schlägt danach korrekt mit einem State-Fehler fehl, statt
 * fälschlich mit vertauschtem Nonce durchzulaufen.
 */
final class SsoFlowSession
{
    private const PENDING_KEY = 'vereinsportal.sso.pending';

    /** Maximale Lebensdauer eines nicht abgeschlossenen Anmeldevorgangs. */
    private const MAX_AGE_SECONDS = 600;

    private readonly Session $session;

    public function __construct(Request $request)
    {
        $this->session = $request->session();
    }

    /** @param array{state: string, nonce: string, code_verifier: string} $flow */
    public function start(array $flow): void
    {
        $this->session->put(self::PENDING_KEY, [...$flow, 'started_at' => now()->timestamp]);
    }

    /**
     * Holt den laufenden Anmeldevorgang zu einem `state` und entfernt ihn
     * bei Übereinstimmung sofort (einmalige Verwendung). Liefert `null` bei
     * fehlendem, unpassendem oder abgelaufenem `state` – ohne Unterscheidung
     * in der Fehlermeldung nach außen.
     *
     * @return array{state: string, nonce: string, code_verifier: string}|null
     */
    public function consume(string $state): ?array
    {
        /** @var array{state?: string, nonce?: string, code_verifier?: string, started_at?: int}|null $pending */
        $pending = $this->session->get(self::PENDING_KEY);

        if ($pending === null || ! is_string($pending['state'] ?? null) || ! hash_equals($pending['state'], $state)) {
            return null;
        }

        $this->session->forget(self::PENDING_KEY);

        $startedAt = is_int($pending['started_at'] ?? null) ? $pending['started_at'] : 0;

        if (now()->timestamp - $startedAt > self::MAX_AGE_SECONDS) {
            return null;
        }

        if (! is_string($pending['nonce'] ?? null) || ! is_string($pending['code_verifier'] ?? null)) {
            return null;
        }

        return [
            'state' => $pending['state'],
            'nonce' => $pending['nonce'],
            'code_verifier' => $pending['code_verifier'],
        ];
    }
}
