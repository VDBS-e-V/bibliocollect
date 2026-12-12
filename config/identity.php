<?php

declare(strict_types=1);

return [
    'patron_link_code_ttl_minutes' => 30,

    // Anmeldung über das Vereinsportal (SSO), vorerst nur für Admins/Entwickler (siehe docs/VEREINSPORTAL_SSO.md).
    'vereinsportal_sso' => [
        'enabled' => env('VEREINSPORTAL_SSO_ENABLED', false),
        // Bestehende BiblioCollect-Rollen (config/authorization.php), die sich über das Vereinsportal anmelden dürfen.
        'eligible_roles' => ['management', 'technical_admin'],
        'scopes' => 'openid email profile',
    ],
];
