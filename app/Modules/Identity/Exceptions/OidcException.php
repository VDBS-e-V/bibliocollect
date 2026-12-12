<?php

declare(strict_types=1);

namespace App\Modules\Identity\Exceptions;

use RuntimeException;

/** Jede Abweichung im OIDC-Fluss gegen das Vereinsportal (fail-closed, siehe VereinsportalSsoController). */
final class OidcException extends RuntimeException {}
