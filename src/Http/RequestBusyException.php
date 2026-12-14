<?php

declare(strict_types=1);

namespace DomainSolutions\Http;

use RuntimeException;

/**
 * Raised when an HTTP request cannot enter the concurrency gate before its
 * bounded queue wait expires. Callers should surface this as backpressure
 * (HTTP 429 with Retry-After) rather than keeping a PHP-FPM worker blocked.
 */
final class RequestBusyException extends RuntimeException
{
    public function __construct(string $message, public readonly int $retryAfter = 1)
    {
        parent::__construct($message);
    }
}
