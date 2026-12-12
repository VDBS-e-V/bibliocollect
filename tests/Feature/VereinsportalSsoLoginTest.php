<?php

declare(strict_types=1);

use App\Models\User;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

const VP_BASE_URL = 'https://vereinsportal.test';

/** @return array{0: string, 1: array<string, mixed>} private key PEM, JWK */
function vereinsportalTestKey(): array
{
    $resource = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($resource, $privateKeyPem);
    $details = openssl_pkey_get_details($resource);

    $jwk = [
        'kty' => 'RSA',
        'kid' => 'test-key',
        'use' => 'sig',
        'alg' => 'RS256',
        'n' => rtrim(strtr(base64_encode($details['rsa']['n']), '+/', '-_'), '='),
        'e' => rtrim(strtr(base64_encode($details['rsa']['e']), '+/', '-_'), '='),
    ];

    return [$privateKeyPem, $jwk];
}

function fakeVereinsportalDiscovery(array $jwk): void
{
    Http::fake([
        VP_BASE_URL.'/.well-known/openid-configuration' => Http::response([
            'issuer' => VP_BASE_URL,
            'authorization_endpoint' => VP_BASE_URL.'/oauth/authorize',
            'token_endpoint' => VP_BASE_URL.'/oauth/token',
            'jwks_uri' => VP_BASE_URL.'/.well-known/jwks.json',
        ]),
        VP_BASE_URL.'/.well-known/jwks.json' => Http::response(['keys' => [$jwk]]),
    ]);
}

/** @return array{state: string, nonce: string} */
function startVereinsportalLogin(): array
{
    test()->get(route('login.vereinsportal'))->assertRedirect();

    /** @var array{state: string, nonce: string, code_verifier: string} $pending */
    $pending = session('vereinsportal.sso.pending');

    return ['state' => $pending['state'], 'nonce' => $pending['nonce']];
}

function fakeVereinsportalToken(string $privateKeyPem, string $nonce, string $sub, ?string $email): void
{
    $claims = array_filter([
        'iss' => VP_BASE_URL,
        'aud' => 'bibliocollect-test',
        'sub' => $sub,
        'nonce' => $nonce,
        'iat' => now()->timestamp,
        'exp' => now()->addMinutes(5)->timestamp,
        'email' => $email,
    ], static fn (mixed $value): bool => $value !== null);

    $idToken = JWT::encode($claims, $privateKeyPem, 'RS256', 'test-key');

    Http::fake([
        VP_BASE_URL.'/oauth/token' => Http::response(['access_token' => 'at-test', 'id_token' => $idToken, 'expires_in' => 3600]),
    ]);
}

beforeEach(function (): void {
    config([
        'identity.vereinsportal_sso.enabled' => true,
        'identity.vereinsportal_sso.eligible_roles' => ['management', 'technical_admin'],
        'services.vereinsportal.base_url' => VP_BASE_URL,
        'services.vereinsportal.client_id' => 'bibliocollect-test',
        'services.vereinsportal.client_secret' => 'test-secret',
    ]);
});

it('zeigt den Vereinsportal-Button auf der Anmeldeseite nur wenn aktiviert', function (): void {
    $this->get(route('login'))->assertOk()->assertSee('Mit Vereinsportal anmelden');

    config(['identity.vereinsportal_sso.enabled' => false]);

    $this->get(route('login'))->assertOk()->assertDontSee('Mit Vereinsportal anmelden');
});

it('liefert 404, wenn die Vereinsportal-Anmeldung abgeschaltet ist', function (): void {
    config(['identity.vereinsportal_sso.enabled' => false]);

    $this->get(route('login.vereinsportal'))->assertNotFound();
    $this->get(route('login.vereinsportal.callback'))->assertNotFound();
});

it('meldet ein berechtigtes Konto per E-Mail-Abgleich an und merkt sich das verknüpfte Konto', function (): void {
    [$privateKeyPem, $jwk] = vereinsportalTestKey();
    $user = User::factory()->create(['email' => 'leitung@beispielschule.de']);
    $user->roleAssignments()->create(['role_key' => 'management']);

    fakeVereinsportalDiscovery($jwk);
    $pending = startVereinsportalLogin();
    fakeVereinsportalToken($privateKeyPem, $pending['nonce'], 'vp-sub-123', 'leitung@beispielschule.de');

    $this->get(route('login.vereinsportal.callback', ['state' => $pending['state'], 'code' => 'test-code']))
        ->assertRedirect(route('portal.home'));

    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->vereinsportal_sub)->toBe('vp-sub-123');
    expect($user->fresh()->vereinsportal_linked_at)->not->toBeNull();
});

it('lehnt eine E-Mail ohne berechtigte Rolle ab', function (): void {
    [$privateKeyPem, $jwk] = vereinsportalTestKey();
    User::factory()->create(['email' => 'schueler@beispielschule.de']);
    // Keine Rollenzuweisung -> nicht berechtigt.

    fakeVereinsportalDiscovery($jwk);
    $pending = startVereinsportalLogin();
    fakeVereinsportalToken($privateKeyPem, $pending['nonce'], 'vp-sub-456', 'schueler@beispielschule.de');

    $this->get(route('login.vereinsportal.callback', ['state' => $pending['state'], 'code' => 'test-code']))
        ->assertRedirect(route('login'));

    $this->assertGuest();
    expect(session('sso_error'))->toContain('nicht für die Anmeldung freigeschaltet');
});

it('lehnt ab, wenn keine BiblioCollect-E-Mail zum Vereinsportal-Konto passt', function (): void {
    [$privateKeyPem, $jwk] = vereinsportalTestKey();

    fakeVereinsportalDiscovery($jwk);
    $pending = startVereinsportalLogin();
    fakeVereinsportalToken($privateKeyPem, $pending['nonce'], 'vp-sub-789', 'unbekannt@example.org');

    $this->get(route('login.vereinsportal.callback', ['state' => $pending['state'], 'code' => 'test-code']))
        ->assertRedirect(route('login'));

    $this->assertGuest();
});

it('lehnt einen Rückruf mit unpassendem state ab', function (): void {
    [$privateKeyPem, $jwk] = vereinsportalTestKey();
    $user = User::factory()->create(['email' => 'leitung@beispielschule.de']);
    $user->roleAssignments()->create(['role_key' => 'management']);

    fakeVereinsportalDiscovery($jwk);
    $pending = startVereinsportalLogin();
    fakeVereinsportalToken($privateKeyPem, $pending['nonce'], 'vp-sub-123', 'leitung@beispielschule.de');

    $this->get(route('login.vereinsportal.callback', ['state' => 'falscher-state', 'code' => 'test-code']))
        ->assertRedirect(route('login'));

    $this->assertGuest();
});

it('bleibt beim Passwort-Login nutzbar, wenn das Vereinsportal beim Start nicht erreichbar ist', function (): void {
    Http::fake([
        VP_BASE_URL.'/.well-known/openid-configuration' => Http::response('', 503),
    ]);

    $this->get(route('login.vereinsportal'))->assertRedirect(route('login'));

    expect(session('sso_error'))->toContain('nicht erreichbar');
});
