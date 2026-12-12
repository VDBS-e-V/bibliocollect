<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services\Sso;

use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Verknüpft ein bestehendes BiblioCollect-Konto mit dem Vereinsportal-Konto
 * per E-Mail-Abgleich, nur für die in `config('identity.vereinsportal_sso.eligible_roles')`
 * genannten Rollen (siehe docs/VEREINSPORTAL_SSO.md). Bewusst ohne
 * Unterscheidung zwischen „kein Konto mit dieser E-Mail“, „Konto gesperrt“
 * und „Rolle nicht berechtigt“ nach außen – das würde E-Mail-Adressen
 * erraten lassen.
 */
final class VereinsportalAccountLinker
{
    /** @param list<string> $eligibleRoles */
    public function __construct(private readonly array $eligibleRoles) {}

    /**
     * @param  array<string, mixed>  $idTokenClaims
     */
    public function resolve(array $idTokenClaims): ?User
    {
        $sub = $idTokenClaims['sub'] ?? null;
        $email = $idTokenClaims['email'] ?? null;

        if (! is_string($sub) || $sub === '') {
            return null;
        }

        if (! is_string($email) || $email === '') {
            return null;
        }

        $user = User::query()->where('email', $email)->whereNull('disabled_at')->first();

        if ($user === null) {
            return null;
        }

        if (array_intersect($user->roleKeys(), $this->eligibleRoles) === []) {
            return null;
        }

        $user->forceFill([
            'vereinsportal_sub' => $sub,
            'vereinsportal_linked_at' => Carbon::now(),
        ])->save();

        return $user;
    }
}
