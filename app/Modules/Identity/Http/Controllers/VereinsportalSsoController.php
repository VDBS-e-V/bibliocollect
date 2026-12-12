<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Exceptions\OidcException;
use App\Modules\Identity\Services\Sso\OidcClient;
use App\Modules\Identity\Services\Sso\Pkce;
use App\Modules\Identity\Services\Sso\SsoFlowSession;
use App\Modules\Identity\Services\Sso\VereinsportalAccountLinker;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Anmeldung über das Vereinsportal (SSO), parallel zur E-Mail/Passwort-
 * Anmeldung und vorerst nur für Admins/Entwickler (siehe docs/VEREINSPORTAL_SSO.md).
 * Jede Abweichung (Portal nicht erreichbar, ungültiges State/Nonce/ID-Token,
 * kein passendes oder nicht berechtigtes Konto) wird fail-closed als
 * abgelehnte Anmeldung behandelt, nie als stiller Fallback.
 */
final class VereinsportalSsoController extends Controller
{
    public function __construct(
        private readonly OidcClient $client,
        private readonly SsoFlowSession $flow,
        private readonly VereinsportalAccountLinker $linker,
    ) {}

    public function redirect(): RedirectResponse
    {
        abort_unless((bool) config('identity.vereinsportal_sso.enabled'), 404);

        $state = Pkce::generateState();
        $nonce = Pkce::generateNonce();
        $codeVerifier = Pkce::generateCodeVerifier();

        try {
            $authorizationUrl = $this->client->authorizationUrl($state, $nonce, Pkce::codeChallengeFor($codeVerifier));
        } catch (OidcException $exception) {
            // Das Vereinsportal nicht erreichbar zu haben, darf die parallel weiterhin mögliche
            // E-Mail/Passwort-Anmeldung nicht als rohen Serverfehler zeigen.
            Log::warning('Vereinsportal-Anmeldung: Portal beim Start des Anmeldevorgangs nicht erreichbar.', ['message' => $exception->getMessage()]);

            return redirect()->route('login')->with('sso_error', 'Das Vereinsportal ist gerade nicht erreichbar. Bitte mit E-Mail und Passwort anmelden oder später erneut versuchen.');
        }

        $this->flow->start(['state' => $state, 'nonce' => $nonce, 'code_verifier' => $codeVerifier]);

        return redirect()->away($authorizationUrl);
    }

    public function callback(Request $request): RedirectResponse
    {
        abort_unless((bool) config('identity.vereinsportal_sso.enabled'), 404);

        if ($request->filled('error')) {
            Log::info('Vereinsportal-Anmeldung vom Portal abgelehnt.', ['error' => (string) $request->string('error')]);

            return redirect()->route('login')->with('sso_error', 'Die Anmeldung wurde abgebrochen.');
        }

        $state = (string) $request->string('state');
        $code = (string) $request->string('code');

        if ($state === '' || $code === '') {
            return redirect()->route('login')->with('sso_error', 'Ungültiger Rückruf vom Vereinsportal.');
        }

        $pending = $this->flow->consume($state);

        if ($pending === null) {
            return redirect()->route('login')->with('sso_error', 'Der Anmeldevorgang ist abgelaufen oder ungültig. Bitte erneut anmelden.');
        }

        try {
            $claims = $this->client->exchangeCode($code, $pending['code_verifier'], $pending['nonce']);
        } catch (OidcException $exception) {
            Log::warning('Vereinsportal-Anmeldung fehlgeschlagen.', ['message' => $exception->getMessage()]);

            return redirect()->route('login')->with('sso_error', 'Die Anmeldung über das Vereinsportal ist fehlgeschlagen. Bitte erneut versuchen.');
        }

        $user = $this->linker->resolve($claims);

        if ($user === null) {
            return redirect()->route('login')->with('sso_error', 'Dieses Vereinsportal-Konto ist bei BiblioCollect nicht für die Anmeldung freigeschaltet.');
        }

        Auth::login($user);
        $request->session()->regenerate();

        // $user (App\Models\User) implementiert MustVerifyEmail immer, anders als das lose
        // typisierte Authenticatable von $request->user() im klassischen LoginController.
        if (! $user->hasVerifiedEmail()) {
            return redirect()->route('verification.notice');
        }

        return redirect()->intended(route('portal.home'));
    }
}
