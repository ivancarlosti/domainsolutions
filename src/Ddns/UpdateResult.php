<?php

declare(strict_types=1);

namespace DomainSolutions\Ddns;

final class UpdateResult
{
    public function __construct(
        public readonly string $code,
        public readonly int $httpStatus,
        public readonly string $message = ''
    ) {
    }

    public static function good(): self
    {
        return new self('good', 200, 'DNS record updated.');
    }

    public static function unchanged(): self
    {
        return new self('nochg', 200, 'Address is unchanged.');
    }

    public static function badAuth(): self
    {
        return new self('badauth', 401, 'Invalid hostname or password.');
    }

    public static function notFqdn(): self
    {
        return new self('notfqdn', 400, 'Invalid hostname.');
    }

    public static function dnsError(string $message = ''): self
    {
        return new self('dnserror', 502, $message);
    }

    public static function abuse(): self
    {
        return new self('abuse', 429, 'Too many failed authentication attempts.');
    }
}
