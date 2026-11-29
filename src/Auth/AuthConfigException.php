<?php

declare(strict_types=1);

namespace DomainSolutions\Auth;

use RuntimeException;

/**
 * Raised when the authentication environment variables are not usable.
 *
 * The message is safe to show to operators: it lists which variables are
 * missing or invalid and never contains a configured secret.
 */
final class AuthConfigException extends RuntimeException
{
}
